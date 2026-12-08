<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('role', 20)->default('admin')->after('email');
            });
        }

        Schema::table('vps_servers', function (Blueprint $table): void {
            if (! Schema::hasColumn('vps_servers', 'agent_token')) {
                $table->text('agent_token')->nullable()->after('agent_endpoint_url');
            }
            if (! Schema::hasColumn('vps_servers', 'is_maintenance')) {
                $table->boolean('is_maintenance')->default(false)->after('is_active');
            }
        });

        Schema::table('websites', function (Blueprint $table): void {
            if (! Schema::hasColumn('websites', 'is_maintenance')) {
                $table->boolean('is_maintenance')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('websites', 'ssl_expires_at')) {
                $table->timestamp('ssl_expires_at')->nullable()->after('response_time_ms');
            }
            if (! Schema::hasColumn('websites', 'ssl_days_remaining')) {
                $table->integer('ssl_days_remaining')->nullable()->after('ssl_expires_at');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('role');
            });
        }

        Schema::table('vps_servers', function (Blueprint $table): void {
            $cols = array_filter(['agent_token', 'is_maintenance'], fn (string $c) => Schema::hasColumn('vps_servers', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('websites', function (Blueprint $table): void {
            $cols = array_filter(['is_maintenance', 'ssl_expires_at', 'ssl_days_remaining'], fn (string $c) => Schema::hasColumn('websites', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
