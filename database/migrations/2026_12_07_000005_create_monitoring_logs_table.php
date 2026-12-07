<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitoring_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('target_type', 20); // website | vps
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_name');
            $table->string('check_category', 30)->nullable(); // live_only | live_and_system | vps_metrics
            $table->string('status', 32); // online | redirect | down | login_failed | aman | warning | penuh
            $table->boolean('is_healthy')->default(true);
            $table->integer('http_status')->nullable();
            $table->string('login_status', 20)->nullable();
            $table->integer('response_time_ms')->nullable();
            $table->decimal('cpu_usage', 5, 2)->nullable();
            $table->decimal('ram_usage', 5, 2)->nullable();
            $table->decimal('disk_usage', 5, 2)->nullable();
            $table->string('summary')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index(['target_type', 'target_id', 'checked_at']);
            $table->index('is_healthy');
            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitoring_logs');
    }
};
