<?php

// Settings for the admin monitoring dashboard (/admin/monitor).
// Every value can be overridden from .env; defaults suit the EC2 stack.
return [
    // Where the health probe and the daily load test send requests. Inside the
    // container nginx listens on :80. Point at the public URL to include Apache/TLS.
    'target_url'  => env('MONITOR_TARGET_URL', 'http://127.0.0.1'),
    'health_path' => '/health',

    // Host Apache logs (bind-mounted read-only into the container, see docker-compose.ec2.yml).
    'apache_access_log' => env('MONITOR_APACHE_ACCESS_LOG', '/var/log/apache2/other_vhosts_access.log'),
    'apache_error_log'  => env('MONITOR_APACHE_ERROR_LOG', '/var/log/apache2/error.log'),

    // Only the tail of each log is read, so parsing stays cheap.
    'log_tail_bytes'  => (int) env('MONITOR_LOG_TAIL_BYTES', 5_000_000),
    'retention_days'  => (int) env('MONITOR_RETENTION_DAYS', 30),

    'thresholds' => [
        'cpu_warn'        => (int) env('MONITOR_CPU_WARN', 80),   // %
        'mem_warn'        => (int) env('MONITOR_MEM_WARN', 85),   // %
        'disk_warn'       => (int) env('MONITOR_DISK_WARN', 85),  // %
        'slow_ms'         => (int) env('MONITOR_SLOW_MS', 800),   // p95 response time
        'error_rate_warn' => (int) env('MONITOR_ERROR_RATE_WARN', 5), // % of 5xx
    ],

    // Daily load test: deliberately small. Each round fires `workers` parallel
    // requests, then waits `delay_ms`, for `duration` seconds.
    'loadtest' => [
        'time'     => env('MONITOR_LOADTEST_TIME', '03:30'),
        'paths'    => array_values(array_filter(array_map('trim', explode(',', env('MONITOR_LOADTEST_PATHS', '/health,/login'))))),
        'workers'  => (int) env('MONITOR_LOADTEST_WORKERS', 2),
        'duration' => (int) env('MONITOR_LOADTEST_DURATION', 30),
        'delay_ms' => (int) env('MONITOR_LOADTEST_DELAY_MS', 250),
    ],
];
