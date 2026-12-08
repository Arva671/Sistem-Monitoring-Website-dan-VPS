<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vps_servers', function (Blueprint $table) {
            $table->decimal('ram_total_gb', 8, 2)->nullable()->after('threshold_percent');
            $table->decimal('disk_total_gb', 10, 2)->nullable()->after('ram_total_gb');
        });
    }

    public function down(): void
    {
        Schema::table('vps_servers', function (Blueprint $table) {
            $table->dropColumn(['ram_total_gb', 'disk_total_gb']);
        });
    }
};
