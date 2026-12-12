<?php

namespace App\Services\Monitor;

/**
 * Parses the tail of the Laravel log and the host's Apache access/error logs.
 * Every method returns a plain array, or ['error' => '...'] if the log can't be read.
 */
class LogAnalyzer
{
    private const ERROR_LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    /** Last N bytes of a file as lines (a cut-off first line is dropped). */
    private function tail(?string $path): ?array
    {
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $max  = config('monitor.log_tail_bytes');
        $size = filesize($path);
        $fh   = fopen($path, 'rb');
        if ($size > $max) {
            fseek($fh, $size - $max);
        }
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        $lines = explode("\n", $data);
        if ($size > $max) {
            array_shift($lines);
        }

        return $lines;
    }

    /** Hour buckets (epoch of each hour start), oldest first. */
    private function buckets(int $hours): array
    {
        $end = intdiv(time(), 3600) * 3600;
        $out = [];
        for ($i = $hours - 1; $i >= 0; $i--) {
            $out[$end - $i * 3600] = 0;
        }

        return $out;
    }

    private function label(int $epoch, int $hours): string
    {
        return date($hours > 24 ? 'd H:00' : 'H:00', $epoch);
    }

    public function laravel(int $hours): array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $lines = $this->tail($files[0] ?? null);
        if ($lines === null) {
            return ['error' => 'Laravel log not found or unreadable'];
        }

        $cutoff = time() - $hours * 3600;
        $hourAgo = time() - 3600;
        $levels = [];
        $hourly = [];
        foreach (array_keys($this->buckets($hours)) as $b) {
            $hourly[$b] = ['err' => 0, 'warn' => 0];
        }
        $groups = [];
        $recent = [];
        $err1h = 0;
        $exceptions = 0;

        foreach ($lines as $line) {
            if (! preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)[^\]]*\] (\w+)\.(\w+): (.*)/', $line, $m)) {
                continue;
            }
            $ts = strtotime($m[1]);
            if ($ts === false || $ts < $cutoff) {
                continue;
            }
            $lvl = strtoupper($m[3]);
            $levels[$lvl] = ($levels[$lvl] ?? 0) + 1;
            $isErr  = in_array($lvl, self::ERROR_LEVELS, true);
            $isWarn = $lvl === 'WARNING';
            $b = intdiv($ts, 3600) * 3600;
            if (isset($hourly[$b])) {
                $hourly[$b][$isErr ? 'err' : 'warn'] += ($isErr || $isWarn) ? 1 : 0;
            }
            if (! $isErr && ! $isWarn) {
                continue;
            }
            $msg = mb_substr($m[4], 0, 240);
            $recent[] = ['time' => $m[1], 'level' => $lvl, 'message' => $msg];
            if ($isErr) {
                $key = preg_replace('/\d+/', 'N', mb_substr($msg, 0, 120));
                $groups[$key] = ($groups[$key] ?? 0) + 1;
                $exceptions += str_contains($m[4], '"exception":"[object]') ? 1 : 0;
                $err1h += $ts >= $hourAgo ? 1 : 0;
            }
        }
        arsort($groups);

        $series = [];
        foreach ($hourly as $b => $v) {
            $series[] = ['t' => $this->label($b, $hours)] + $v;
        }

        return [
            'levels'     => $levels,
            'hourly'     => $series,
            'top'        => array_map(fn ($k, $v) => [$k, $v], array_keys(array_slice($groups, 0, 6, true)), array_values(array_slice($groups, 0, 6, true))),
            'recent'     => array_reverse(array_slice($recent, -15)),
            'err_1h'     => $err1h,
            'exceptions' => $exceptions,
        ];
    }

    public function apacheAccess(int $hours): array
    {
        $lines = $this->tail(config('monitor.apache_access_log'));
        if ($lines === null) {
            return ['error' => 'Apache access log not readable (is /var/log/apache2 mounted?)'];
        }

        $now = time();
        $cutoff = $now - $hours * 3600;
        $hourAgo = $now - 3600;
        $hourly = [];
        foreach (array_keys($this->buckets($hours)) as $b) {
            $hourly[$b] = ['ok' => 0, 'c4' => 0, 'c5' => 0];
        }
        $classes = ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0];
        $paths = $errPaths = $ips = $times = [];
        $recent5 = [];
        $total = $bytes = $h1 = $h1_5xx = $h1_404 = 0;

        foreach ($lines as $line) {
            if (! preg_match('~^(?:(\S+:\d+) )?(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+)~', $line, $m)) {
                continue;
            }
            $ts = $times[$m[3]] ??= (\DateTime::createFromFormat('d/M/Y:H:i:s O', $m[3])?->getTimestamp() ?: 0);
            if ($ts < $cutoff) {
                continue;
            }
            $status = (int) $m[6];
            $class  = intdiv($status, 100) . 'xx';
            $path   = preg_replace('~/\d+(?=/|$)~', '/{id}', explode('?', $m[5])[0]);
            $path   = mb_substr($path, 0, 80);

            $total++;
            $bytes += (int) $m[7];
            $classes[$class] = ($classes[$class] ?? 0) + 1;
            $paths[$path] = ($paths[$path] ?? 0) + 1;
            $ips[$m[2]]   = ($ips[$m[2]] ?? 0) + 1;

            $b = intdiv($ts, 3600) * 3600;
            if (isset($hourly[$b])) {
                $hourly[$b][$status >= 500 ? 'c5' : ($status >= 400 ? 'c4' : 'ok')]++;
            }
            if ($status >= 400) {
                $k = "$status $path";
                $errPaths[$k] = ($errPaths[$k] ?? 0) + 1;
            }
            if ($status >= 500) {
                $recent5[] = ['time' => date('Y-m-d H:i:s', $ts), 'status' => $status, 'path' => $m[4] . ' ' . $path, 'ip' => $m[2]];
            }
            if ($ts >= $hourAgo) {
                $h1++;
                $h1_5xx += $status >= 500 ? 1 : 0;
                $h1_404 += $status === 404 ? 1 : 0;
            }
        }
        arsort($paths);
        arsort($errPaths);
        arsort($ips);

        $series = [];
        foreach ($hourly as $b => $v) {
            $series[] = ['t' => $this->label($b, $hours)] + $v;
        }
        $pairs = fn (array $a, int $n) => array_map(fn ($k, $v) => [$k, $v], array_keys(array_slice($a, 0, $n, true)), array_values(array_slice($a, 0, $n, true)));

        return [
            'total'      => $total,
            'bytes'      => $bytes,
            'classes'    => $classes,
            'hourly'     => $series,
            'top_paths'  => $pairs($paths, 10),
            'top_errors' => $pairs($errPaths, 8),
            'top_ips'    => $pairs($ips, 6),
            'recent_5xx' => array_reverse(array_slice($recent5, -8)),
            'last_hour'  => ['total' => $h1, 'e5xx' => $h1_5xx, 'e404' => $h1_404],
        ];
    }

    public function apacheError(int $hours): array
    {
        $lines = $this->tail(config('monitor.apache_error_log'));
        if ($lines === null) {
            return ['error' => 'Apache error log not readable (is /var/log/apache2 mounted?)'];
        }

        $cutoff = time() - $hours * 3600;
        $hourAgo = time() - 3600;
        $levels = $groups = $recent = [];
        $hourly = [];
        foreach (array_keys($this->buckets($hours)) as $b) {
            $hourly[$b] = ['err' => 0, 'warn' => 0];
        }
        $err1h = 0;
        $texts = '';

        foreach ($lines as $line) {
            if (! preg_match('/^\[([^\]]+)\] \[([^\]]+)\](?: \[pid [^\]]+\])?(?: \[client [^\]]+\])? (.*)$/', $line, $m)
                || ! preg_match('/^\w+ (\w+) (\d+) (\d\d:\d\d:\d\d)(?:\.\d+)? (\d{4})/', $m[1], $t)) {
                continue;
            }
            $ts = strtotime("{$t[2]} {$t[1]} {$t[4]} {$t[3]}");
            if ($ts === false || $ts < $cutoff) {
                continue;
            }
            $lvl = str_contains($m[2], ':') ? substr(strrchr($m[2], ':'), 1) : $m[2];
            $levels[$lvl] = ($levels[$lvl] ?? 0) + 1;
            $isErr  = in_array($lvl, ['error', 'crit', 'alert', 'emerg'], true);
            $isWarn = $lvl === 'warn';
            if (! $isErr && ! $isWarn) {
                continue;
            }
            $b = intdiv($ts, 3600) * 3600;
            if (isset($hourly[$b])) {
                $hourly[$b][$isErr ? 'err' : 'warn']++;
            }
            $msg = mb_substr($m[3], 0, 240);
            $recent[] = ['time' => date('Y-m-d H:i:s', $ts), 'level' => $lvl, 'message' => $msg];
            $key = preg_replace('/\d+/', 'N', mb_substr($msg, 0, 100));
            $groups[$key] = ($groups[$key] ?? 0) + 1;
            $err1h += ($isErr && $ts >= $hourAgo) ? 1 : 0;
            $texts .= $msg . "\n";
        }
        arsort($groups);
        $series = [];
        foreach ($hourly as $b => $v) {
            $series[] = ['t' => $this->label($b, $hours)] + $v;
        }

        return [
            'levels' => $levels,
            'hourly' => $series,
            'top'    => array_map(fn ($k, $v) => [$k, $v], array_keys(array_slice($groups, 0, 5, true)), array_values(array_slice($groups, 0, 5, true))),
            'recent' => array_reverse(array_slice($recent, -15)),
            'err_1h' => $err1h,
            'texts'  => mb_substr($texts, -20000),
        ];
    }
}
