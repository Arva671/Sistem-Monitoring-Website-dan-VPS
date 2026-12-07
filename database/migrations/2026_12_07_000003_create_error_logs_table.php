<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('target_type'); // website | vps
            $table->unsignedBigInteger('target_id');
            $table->string('target_name');
            $table->string('category'); // website_down | redirect_detected | login_failed | vps_resource_full
            $table->string('http_code')->nullable();
            $table->integer('response_time_ms')->nullable();
            $table->string('initial_url')->nullable();
            $table->string('redirect_url')->nullable();
            $table->text('technical_log')->nullable();
            $table->boolean('wa_sent')->default(false);
            $table->string('status')->default('unresolved'); // unresolved | resolved
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['target_type', 'target_id']);
            $table->index('category');
            $table->index('status');
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_logs');
    }
};
