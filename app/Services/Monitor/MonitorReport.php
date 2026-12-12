<?php

namespace App\Services\Monitor;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Assembles everything the monitoring page shows. */
class MonitorReport
{
    public function __construct(
        private SystemMetrics $sys,
        private LogAnalyzer $logs,
        private Bottlenecks $bottlenecks,
    ) {}

    public function live(): array
    {
        return $this->sys->snapshot();
    }

    /** Cached for 20 s so several open tabs don't re-parse the logs. */
    public function data(int $hours): array
    {
        return Cache::remember("monitor.data.$hours", 20, fn () => $this->build($hours));
    }

    private function build(int $hours): array
    {
        $d = [
            'live'         => $this->sys->snapshot(0.3),
            'laravel'      => $this->safe(fn () => $this->logs->laravel($hours)),
            'access'       => $this->safe(fn () => $this->logs->apacheAccess($hours)),
            'apache_error' => $this->safe(fn () => $this->logs->apacheError($hours)),
            'history'      => [],
            'stats'        => [],
            'loadtests'    => [],
        ];
        $d = array_merge($d, $this->fromDb($hours));
        $d['findings'] = $this->bottlenecks->analyze($d);
        unset($d['apache_error']['texts']);
        $d['thresholds'] = config('monitor.thresholds');
        $d['generated'] = date('Y-m-d H:i:s');

        return $d;
    }

    private function safe(callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'Could not analyse: ' . $e->getMessage()];
        }
    }

    private function fromDb(int $hours): array
    {
        $now = time();

        // Chart history, averaged into ≤ ~288 buckets.
        $rows = DB::table('monitor_samples')->where('ts', '>=', $now - $hours * 3600)->orderBy('ts')->get();
        $step = max(300, intdiv($hours * 3600, 288));
        $buckets = [];
        foreach ($rows as $r) {
            $buckets[intdiv($r->ts, $step) * $step][] = $r;
        }
        $history = [];
        foreach ($buckets as $t => $g) {
            $avg = fn (string $k) => round(array_sum(array_column($g, $k)) / count($g), 1);
            $ms = array_filter(array_column($g, 'probe_ms'), fn ($v) => $v !== null);
            $history[] = [
                't' => $t, 'cpu' => $avg('cpu'), 'mem' => $avg('mem'), 'disk' => $avg('disk'),
                'probe_ms' => $ms ? round(array_sum($ms) / count($ms), 1) : null,
            ];
        }

        // Recent stats + 7-day baseline for the analysis rules.
        $stats = [];
        $last15 = DB::table('monitor_samples')->where('ts', '>=', $now - 900);
        if ($last15->count() > 0) {
            $stats['cpu15'] = round((float) $last15->avg('cpu'), 1);
            $stats['mem15'] = round((float) DB::table('monitor_samples')->where('ts', '>=', $now - 900)->avg('mem'), 1);
        }
        $hour = DB::table('monitor_samples')->where('ts', '>=', $now - 3600)->get(['probe_ms', 'probe_status']);
        $stats['probe_n'] = $hour->count();
        $stats['probe_fail'] = $hour->filter(fn ($r) => (int) $r->probe_status === 0 || (int) $r->probe_status >= 500)->count();
        $ok = $hour->filter(fn ($r) => (int) $r->probe_status > 0 && (int) $r->probe_status < 500)->pluck('probe_ms')->filter()->sort()->values();
        $stats['probe_p95'] = $ok->count() ? round($ok[min($ok->count() - 1, (int) floor(0.95 * $ok->count()))], 1) : null;

        $base = DB::table('monitor_samples')->whereBetween('ts', [$now - 7 * 86400, $now - 3600])->get(['cpu', 'mem']);
        if ($base->count() >= 200) {
            foreach (['cpu' => 'cpu15', 'mem' => 'mem15'] as $col => $key) {
                $vals = $base->pluck($col)->all();
                $mean = array_sum($vals) / count($vals);
                $var  = array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $vals)) / count($vals);
                $stats['baseline'][$key] = ['mean' => $mean, 'std' => sqrt($var)];
            }
        }

        $tests = DB::table('monitor_load_tests')->orderByDesc('ts')->limit(30)->get()->map(function ($r) {
            $a = (array) $r;
            foreach (['settings', 'paths', 'series'] as $k) {
                $a[$k] = json_decode($a[$k], true);
            }

            return $a;
        })->all();

        return ['history' => $history, 'stats' => $stats, 'loadtests' => $tests];
    }
}
