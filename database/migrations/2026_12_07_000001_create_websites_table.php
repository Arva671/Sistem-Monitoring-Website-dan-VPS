<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('websites', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('url');
            $table->string('tech_stack');
            $table->string('check_category')->default('live_only'); // live_only | live_and_system
            $table->string('login_endpoint_url')->nullable();
            $table->string('dummy_email')->nullable();
            $table->text('dummy_password')->nullable(); // encrypted cast
            $table->integer('check_interval_minutes')->default(5);
            $table->integer('http_status')->nullable();
            $table->string('live_status')->default('pending'); // pending | online | redirect | down
            $table->string('redirect_target_url')->nullable();
            $table->string('login_status')->default('na'); // na | pending | success | failed
            $table->integer('response_time_ms')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->index('check_category');
            $table->index('live_status');
            $table->index('login_status');
            $table->index('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('websites');
    }
};
