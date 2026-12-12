<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per minute: server resources + health-probe response.
        Schema::create('monitor_samples', function (Blueprint $table) {
            $table->unsignedInteger('ts')->primary();
            $table->float('cpu');
            $table->float('mem');
            $table->float('disk');
            $table->float('load1');
            $table->float('probe_ms')->nullable();
            $table->unsignedSmallInteger('probe_status')->default(0);
        });

        // One row per load-test run.
        Schema::create('monitor_load_tests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('ts')->index();
            $table->unsignedInteger('requests');
            $table->unsignedInteger('failures');
            $table->float('rps');
            $table->float('avg_ms');
            $table->float('p50_ms');
            $table->float('p95_ms');
            $table->float('p99_ms');
            $table->float('max_ms');
            $table->float('cpu_avg');
            $table->float('cpu_max');
            $table->float('mem_avg');
            $table->float('mem_max');
            $table->json('settings');
            $table->json('paths');
            $table->json('series');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_load_tests');
        Schema::dropIfExists('monitor_samples');
    }
};
