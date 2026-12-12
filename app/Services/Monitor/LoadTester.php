<?php

namespace App\Services\Monitor;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Small, configurable load test: each round fires `workers` parallel GETs
 * (cycling through `paths`), then sleeps `delay_ms`, for `duration` seconds.
 * CPU / RAM are sampled about once a second while it runs, and the whole
 * result is stored in monitor_load_tests.
 */
class LoadTester
{
    public function __construct(private SystemMetrics $sys) {}

    public function run(): array
    {
        $cfg     = config('monitor.loadtest');
        $base    = rtrim(config('monitor.target_url'), '/');
        $paths   = $cfg['paths'] ?: [config('monitor.health_path')];
        $workers = max(1, $cfg['workers']);
        $until   = microtime(true) + max(1, $cfg['duration']);
        $started = microtime(true);

        $lat = [];
        $perPath = [];
        $failures = 0;
        $series = [];
        $n = 0;
        $cpuPrev = $this->sys->cpuTimes();
        $lastSample = $started;

        while (microtime(true) < $until) {
            $batch = [];
            for ($i = 0; $i < $workers; $i++) {
                $batch[] = $paths[$n++ % count($paths)];
            }
            $t0 = microtime(true);
            $responses = Http::pool(function (Pool $pool) use ($batch, $base) {
                $reqs = [];
                foreach ($batch as $i => $p) {
                    $reqs[] = $pool->as("r$i")->timeout(15)->get($base . $p);
                }

                return $reqs;
            });
            $wallMs = (microtime(true) - $t0) * 1000;

            foreach ($batch as $i => $p) {
                $r  = $responses["r$i"] ?? null;
                $ok = $r instanceof Response && $r->status() < 400;
                $ms = $r instanceof Response ? (($r->handlerStats()['total_time'] ?? 0) * 1000 ?: $wallMs) : $wallMs;
                $lat[] = $ms;
                $perPath[$p]['ms'][] = $ms;
                $perPath[$p]['fail'] = ($perPath[$p]['fail'] ?? 0) + ($ok ? 0 : 1);
                $failures += $ok ? 0 : 1;
            }

            if (microtime(true) - $lastSample >= 1) {
                $now = $this->sys->cpuTimes();
                $series[] = [
                    'at'  => round(microtime(true) - $started, 1),
                    'cpu' => $this->sys->cpuBetween($cpuPrev, $now),
                    'mem' => $this->sys->memory()['pct'],
                ];
                $cpuPrev = $now;
                $lastSample = microtime(true);
            }
            usleep(max(0, $cfg['delay_ms']) * 1000);
        }

        $elapsed = max(0.001, microtime(true) - $started);
        sort($lat);
        $count = count($lat);
        $pct = fn (float $q) => $count ? round($lat[min($count - 1, (int) floor($q / 100 * $count))], 1) : 0.0;
        $cpus = array_column($series, 'cpu');
        $mems = array_column($series, 'mem');
        $avg  = fn (array $a) => $a ? round(array_sum($a) / count($a), 1) : 0.0;

        $pathStats = [];
        foreach ($perPath as $p => $v) {
            sort($v['ms']);
            $c = count($v['ms']);
            $pathStats[$p] = [
                'requests' => $c,
                'failures' => $v['fail'],
                'avg_ms'   => round(array_sum($v['ms']) / $c, 1),
                'p95_ms'   => round($v['ms'][min($c - 1, (int) floor(0.95 * $c))], 1),
            ];
        }

        $row = [
            'ts'       => time(),
            'requests' => $count,
            'failures' => $failures,
            'rps'      => round($count / $elapsed, 2),
            'avg_ms'   => $count ? round(array_sum($lat) / $count, 1) : 0,
            'p50_ms'   => $pct(50),
            'p95_ms'   => $pct(95),
            'p99_ms'   => $pct(99),
            'max_ms'   => $count ? round(end($lat), 1) : 0,
            'cpu_avg'  => $avg($cpus),
            'cpu_max'  => $cpus ? max($cpus) : 0,
            'mem_avg'  => $avg($mems),
            'mem_max'  => $mems ? max($mems) : 0,
            'settings' => json_encode(['workers' => $workers, 'duration' => $cfg['duration'], 'delay_ms' => $cfg['delay_ms'], 'target' => $base]),
            'paths'    => json_encode($pathStats),
            'series'   => json_encode($series),
        ];
        DB::table('monitor_load_tests')->insert($row);

        return $row;
    }
}
