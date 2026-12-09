<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table): void {
            $table->string('canonical_url', 500)->nullable()->after('ssl_days_remaining');
            $table->string('canonical_status', 32)->default('pending')->after('canonical_url'); // valid | mismatch | missing | pending
            $table->boolean('robots_txt_allowed')->nullable()->after('canonical_status');
            $table->string('meta_robots', 120)->nullable()->after('robots_txt_allowed');
            $table->string('google_index_status', 32)->default('pending')->after('meta_robots'); // indexed | deindexed | unconfigured | error | pending
            $table->timestamp('google_indexed_at')->nullable()->after('google_index_status');
            $table->timestamp('seo_checked_at')->nullable()->after('google_indexed_at');
            $table->json('seo_issues')->nullable()->after('seo_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table): void {
            $table->dropColumn([
                'canonical_url',
                'canonical_status',
                'robots_txt_allowed',
                'meta_robots',
                'google_index_status',
                'google_indexed_at',
                'seo_checked_at',
                'seo_issues',
            ]);
        });
    }
};
