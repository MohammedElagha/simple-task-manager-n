<?php

namespace App\Services\Monitor;

/**
 * Reads host CPU / RAM / disk straight from /proc. Inside a Docker container
 * /proc/stat and /proc/meminfo report the host's values, and "/" sits on the
 * host's root disk, so no agent is needed.
 */
class SystemMetrics
{
    /** @return array{0:int,1:int} [total, idle] jiffies */
    public function cpuTimes(): array
    {
        $line = (string) strtok((string) @file_get_contents('/proc/stat'), "\n");
        $v = array_map('intval', array_slice(preg_split('/\s+/', trim($line)), 1));

        return [array_sum($v), ($v[3] ?? 0) + ($v[4] ?? 0)];
    }

    /** CPU busy % between two cpuTimes() readings. */
    public function cpuBetween(array $a, array $b): float
    {
        $total = $b[0] - $a[0];

        return $total > 0 ? round(100 * (1 - ($b[1] - $a[1]) / $total), 1) : 0.0;
    }

    /** Blocking CPU % over a short window. */
    public function cpuPercent(float $seconds = 1.0): float
    {
        $a = $this->cpuTimes();
        usleep((int) ($seconds * 1_000_000));

        return $this->cpuBetween($a, $this->cpuTimes());
    }

    public function memory(): array
    {
        $m = [];
        foreach (explode("\n", (string) @file_get_contents('/proc/meminfo')) as $l) {
            if (preg_match('/^(\w+):\s+(\d+)/', $l, $x)) {
                $m[$x[1]] = (int) $x[2];
            }
        }
        $total = max(1, $m['MemTotal'] ?? 1);
        $avail = $m['MemAvailable'] ?? 0;
        $swapT = $m['SwapTotal'] ?? 0;

        return [
            'pct'       => round(100 * ($total - $avail) / $total, 1),
            'total_mb'  => intdiv($total, 1024),
            'avail_mb'  => intdiv($avail, 1024),
            'swap_pct'  => $swapT > 0 ? round(100 * ($swapT - ($m['SwapFree'] ?? 0)) / $swapT, 1) : 0.0,
        ];
    }

    public function disk(string $path = '/'): array
    {
        $total = (float) @disk_total_space($path);
        $free  = (float) @disk_free_space($path);

        return [
            'pct'      => $total > 0 ? round(100 * ($total - $free) / $total, 1) : 0.0,
            'total_gb' => round($total / 1073741824, 1),
            'free_gb'  => round($free / 1073741824, 1),
        ];
    }

    public function load(): array
    {
        $l = sys_getloadavg() ?: [0, 0, 0];
        $cores = max(1, substr_count((string) @file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1);

        return ['l1' => round($l[0], 2), 'l5' => round($l[1], 2), 'l15' => round($l[2], 2), 'cores' => $cores];
    }

    public function uptimeSeconds(): int
    {
        return (int) strtok((string) @file_get_contents('/proc/uptime'), ' ');
    }

    /** Everything the live gauges need. */
    public function snapshot(float $cpuWindow = 0.4): array
    {
        return [
            'time'   => time(),
            'cpu'    => $this->cpuPercent($cpuWindow),
            'mem'    => $this->memory(),
            'disk'   => $this->disk(),
            'load'   => $this->load(),
            'uptime' => $this->uptimeSeconds(),
        ];
    }
}
