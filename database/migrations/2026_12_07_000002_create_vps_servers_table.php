<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vps_servers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('ip_address');
            $table->string('agent_endpoint_url');
            $table->integer('threshold_percent')->default(85);
            $table->decimal('cpu_usage', 5, 2)->default(0);
            $table->decimal('ram_usage', 5, 2)->default(0);
            $table->decimal('disk_usage', 5, 2)->default(0);
            $table->string('uptime')->nullable();
            $table->string('status')->default('pending'); // pending | aman | warning | penuh
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vps_servers');
    }
};
