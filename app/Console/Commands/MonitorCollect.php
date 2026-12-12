<?php

namespace App\Console\Commands;

use App\Services\Monitor\SystemMetrics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MonitorCollect extends Command
{
    protected $signature   = 'monitor:collect';
    protected $description = 'Store one CPU/RAM/disk sample plus a health-probe timing (runs every minute)';

    public function handle(SystemMetrics $sys): int
    {
        $cpu = $sys->cpuPercent(1.0);

        $url = rtrim(config('monitor.target_url'), '/') . config('monitor.health_path');
        $t0 = microtime(true);
        try {
            $status = Http::timeout(10)->get($url)->status();
        } catch (\Throwable) {
            $status = 0;
        }
        $ms = round((microtime(true) - $t0) * 1000, 1);

        DB::table('monitor_samples')->updateOrInsert(['ts' => time()], [
            'cpu'          => $cpu,
            'mem'          => $sys->memory()['pct'],
            'disk'         => $sys->disk()['pct'],
            'load1'        => $sys->load()['l1'],
            'probe_ms'     => $status > 0 ? $ms : null,
            'probe_status' => $status,
        ]);

        DB::table('monitor_samples')->where('ts', '<', time() - config('monitor.retention_days') * 86400)->delete();

        return self::SUCCESS;
    }
}
