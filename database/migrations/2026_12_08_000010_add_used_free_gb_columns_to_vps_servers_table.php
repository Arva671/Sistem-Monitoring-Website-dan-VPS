<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vps_servers', function (Blueprint $table) {
            $table->decimal('ram_used_gb', 8, 2)->nullable()->after('ram_total_gb');
            $table->decimal('ram_free_gb', 8, 2)->nullable()->after('ram_used_gb');
            $table->decimal('disk_used_gb', 10, 2)->nullable()->after('disk_total_gb');
            $table->decimal('disk_free_gb', 10, 2)->nullable()->after('disk_used_gb');
        });
    }

    public function down(): void
    {
        Schema::table('vps_servers', function (Blueprint $table) {
            $table->dropColumn(['ram_used_gb', 'ram_free_gb', 'disk_used_gb', 'disk_free_gb']);
        });
    }
};
