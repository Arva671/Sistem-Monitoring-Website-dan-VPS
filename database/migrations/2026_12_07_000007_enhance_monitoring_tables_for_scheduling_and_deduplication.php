<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table): void {
            $table->string('tech_stack', 80)->nullable()->change();
            $table->boolean('is_active')->default(true);
            $table->string('expected_keyword', 120)->nullable();
            $table->string('content_status', 32)->default('pending');
            $table->integer('consecutive_failures')->default(0);

            $table->index('is_active');
        });

        Schema::table('vps_servers', function (Blueprint $table): void {
            $table->integer('check_interval_minutes')->default(5);
            $table->boolean('is_active')->default(true);
            $table->integer('consecutive_failures')->default(0);

            $table->index('is_active');
        });

        Schema::table('error_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('target_id')->nullable()->change();
            $table->string('fingerprint', 64)->nullable();
            $table->integer('occurrence_count')->default(1);
            $table->timestamp('last_occurred_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();

            $table->index('fingerprint');
            $table->index('last_occurred_at');
        });

        DB::table('error_logs')
            ->whereNull('last_occurred_at')
            ->update(['last_occurred_at' => DB::raw('occurred_at')]);

        Schema::table('whatsapp_settings', function (Blueprint $table): void {
            $table->integer('alert_cooldown_minutes')->default(60);
            $table->boolean('notify_on_recovery')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table): void {
            $table->dropColumn(['alert_cooldown_minutes', 'notify_on_recovery']);
        });

        Schema::table('error_logs', function (Blueprint $table): void {
            $table->dropIndex(['fingerprint']);
            $table->dropIndex(['last_occurred_at']);
            $table->dropColumn([
                'fingerprint',
                'occurrence_count',
                'last_occurred_at',
                'resolved_at',
                'resolution_note',
            ]);
        });

        Schema::table('vps_servers', function (Blueprint $table): void {
            $table->dropIndex(['is_active']);
            $table->dropColumn(['check_interval_minutes', 'is_active', 'consecutive_failures']);
        });

        Schema::table('websites', function (Blueprint $table): void {
            $table->dropIndex(['is_active']);
            $table->dropColumn(['is_active', 'expected_keyword', 'content_status', 'consecutive_failures']);
        });
    }
};
