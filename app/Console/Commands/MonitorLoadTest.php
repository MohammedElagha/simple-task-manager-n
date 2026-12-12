<?php

namespace App\Console\Commands;

use App\Services\Monitor\LoadTester;
use Illuminate\Console\Command;

class MonitorLoadTest extends Command
{
    protected $signature   = 'monitor:load-test';
    protected $description = 'Run the small configured load test and store the result (scheduled daily)';

    public function handle(LoadTester $tester): int
    {
        $r = $tester->run();
        $this->info("load test: {$r['requests']} req, {$r['failures']} failed, {$r['rps']} rps, p95 {$r['p95_ms']} ms, cpu max {$r['cpu_max']}%");

        return $r['failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
