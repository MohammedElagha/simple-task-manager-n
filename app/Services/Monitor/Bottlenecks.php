<?php

namespace App\Services\Monitor;

/**
 * Simple rule-based bottleneck detection over the already-collected data.
 * Returns findings: [['sev' => crit|warn|info|ok, 'title' => ..., 'detail' => ...], ...]
 */
class Bottlenecks
{
    public function analyze(array $d): array
    {
        $t = config('monitor.thresholds');
        $f = [];
        $add = function (string $sev, string $title, string $detail) use (&$f) {
            $f[] = ['sev' => $sev, 'title' => $title, 'detail' => $detail];
        };

        $live  = $d['live'];
        $st    = $d['stats'];
        $cpu   = $st['cpu15'] ?? $live['cpu'];
        $mem   = $st['mem15'] ?? $live['mem']['pct'];
        $cpuHi = $cpu >= $t['cpu_warn'];
        $memHi = $mem >= $t['mem_warn'];

        // ── Server resources ──
        if ($cpuHi) {
            $add($cpu >= 95 ? 'crit' : 'warn', 'High CPU', "CPU averaged {$cpu}% over the last 15 min (threshold {$t['cpu_warn']}%).");
        }
        if ($memHi) {
            $add($mem >= 95 ? 'crit' : 'warn', 'High memory use', "RAM at {$mem}% ({$live['mem']['avail_mb']} MB available).");
        }
        if ($live['mem']['swap_pct'] >= 25) {
            $add('warn', 'Swapping', "Swap is {$live['mem']['swap_pct']}% used: the server is short on RAM.");
        }
        if ($live['disk']['pct'] >= $t['disk_warn']) {
            $add($live['disk']['pct'] >= 95 ? 'crit' : 'warn', 'Disk filling up', "Root disk {$live['disk']['pct']}% used ({$live['disk']['free_gb']} GB free).");
        }
        if ($live['load']['l1'] >= 1.5 * $live['load']['cores']) {
            $add('warn', 'Load above core count', "1-min load {$live['load']['l1']} on {$live['load']['cores']} core(s).");
        }
        foreach (['cpu15' => ['CPU', 40], 'mem15' => ['RAM', 60]] as $k => [$name, $floor]) {
            $b = $st['baseline'][$k] ?? null;
            if ($b && isset($st[$k]) && $st[$k] > $floor && $st[$k] > $b['mean'] + 3 * $b['std']) {
                $add('warn', "Unusual $name use", "$name is {$st[$k]}% vs a 7-day norm of " . round($b['mean']) . '% (±' . round($b['std']) . ').');
            }
        }

        // ── Response behaviour (health probe) ──
        if (($st['probe_n'] ?? 0) >= 5) {
            $failRate = 100 * $st['probe_fail'] / $st['probe_n'];
            if ($st['probe_fail'] > 0) {
                $add($failRate > 10 ? 'crit' : 'warn', 'Health probe failing', "{$st['probe_fail']} of {$st['probe_n']} probes in the last hour failed.");
            }
            if (($st['probe_p95'] ?? 0) > $t['slow_ms']) {
                $why = $cpuHi ? 'CPU is also high, so the app looks CPU-bound.'
                    : ($memHi ? 'RAM is also high, so memory pressure is likely.'
                    : 'CPU and RAM are not busy, so suspect the database, PHP-FPM worker limits or an external call.');
                $add('warn', 'Slow responses', "Health-probe p95 is {$st['probe_p95']} ms (limit {$t['slow_ms']} ms). $why");
            }
        }

        // ── Apache access ──
        $a = $d['access'];
        if (! isset($a['error'])) {
            $h = $a['last_hour'];
            if ($h['total'] >= 20 && 100 * $h['e5xx'] / $h['total'] >= $t['error_rate_warn']) {
                $add('crit', 'Server errors (5xx)', "{$h['e5xx']} of {$h['total']} requests in the last hour returned 5xx.");
            } elseif ($h['e5xx'] > 0) {
                $add('warn', '5xx responses', "{$h['e5xx']} request(s) returned 5xx in the last hour.");
            }
            if ($h['total'] >= 20 && 100 * $h['e404'] / $h['total'] >= 20) {
                $add('info', 'Many 404s', "{$h['e404']} of {$h['total']} requests in the last hour were 404 (likely bots probing).");
            }
            if ($a['total'] >= 100 && ! empty($a['top_ips']) && $a['top_ips'][0][1] >= 0.5 * $a['total']) {
                $add('info', 'Traffic dominated by one client', "{$a['top_ips'][0][0]} made {$a['top_ips'][0][1]} of {$a['total']} requests.");
            }
        }

        // ── Laravel ──
        $l = $d['laravel'];
        if (! isset($l['error'])) {
            if ($l['err_1h'] >= 10) {
                $add('crit', 'Many application errors', "{$l['err_1h']} Laravel errors in the last hour.");
            } elseif ($l['err_1h'] > 0) {
                $add('warn', 'Application errors', "{$l['err_1h']} Laravel error(s) in the last hour.");
            }
            if (! empty($l['top']) && $l['top'][0][1] >= 5) {
                $add('warn', 'Repeating error', "×{$l['top'][0][1]}: " . mb_substr($l['top'][0][0], 0, 140));
            }
        }

        // ── Apache error log ──
        $e = $d['apache_error'];
        if (! isset($e['error'])) {
            if (preg_match('/MaxRequestWorkers|server reached|AH00161/i', $e['texts'] ?? '')) {
                $add('crit', 'Apache worker limit reached', 'The Apache error log reports MaxRequestWorkers was reached: requests are queuing.');
            } elseif (preg_match('/AH01114|AH00957|AH00898|proxy.*(timeout|error)|timeout/i', $e['texts'] ?? '')) {
                $add('warn', 'Apache proxy/timeout errors', 'The Apache error log shows proxy or timeout errors talking to the app.');
            }
            if ($e['err_1h'] >= 5) {
                $add('warn', 'Apache errors', "{$e['err_1h']} Apache error-level entries in the last hour.");
            }
        }

        // ── Load tests ──
        $runs = $d['loadtests'];
        if (! $runs) {
            $add('info', 'No load test yet', 'The first automated run is scheduled for ' . config('monitor.loadtest.time') . ' (server time).');
        } else {
            $last = $runs[0];
            $age = (time() - $last['ts']) / 3600;
            if ($age > 36) {
                $add('warn', 'Load test is stale', 'The last load test ran ' . round($age) . ' h ago.');
            }
            if ($last['failures'] > 0) {
                $add('crit', 'Load test failures', "{$last['failures']} of {$last['requests']} requests failed in the latest run.");
            }
            $prev = array_slice(array_column($runs, 'p95_ms'), 1, 14);
            if (count($prev) >= 3) {
                sort($prev);
                $med = $prev[intdiv(count($prev), 2)];
                if ($last['p95_ms'] > 1.5 * $med && $last['p95_ms'] > $med + 50) {
                    $add('warn', 'Load-test regression', "p95 {$last['p95_ms']} ms vs a median of {$med} ms over the previous runs.");
                }
            }
            if ($last['cpu_max'] >= $t['cpu_warn']) {
                $add('warn', 'CPU saturates under load', "CPU peaked at {$last['cpu_max']}% during the latest load test: CPU is the first bottleneck.");
            }
            if ($last['mem_max'] >= $t['mem_warn']) {
                $add('warn', 'RAM tight under load', "RAM peaked at {$last['mem_max']}% during the latest load test.");
            }
            if ($last['p95_ms'] > $t['slow_ms']) {
                $add('warn', 'Slow under load', "Load-test p95 is {$last['p95_ms']} ms (limit {$t['slow_ms']} ms).");
            }
        }

        if (! array_filter($f, fn ($x) => in_array($x['sev'], ['crit', 'warn'], true))) {
            $add('ok', 'No obvious bottlenecks', 'Resources, responses and logs look normal.');
        }
        $order = ['crit' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        usort($f, fn ($x, $y) => $order[$x['sev']] <=> $order[$y['sev']]);

        return $f;
    }
}
