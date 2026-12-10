<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seo_settings')) {
            Schema::create('seo_settings', function (Blueprint $table): void {
                $table->id();
                $table->longText('gsc_service_account_json')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('seo_properties') && ! Schema::hasColumn('seo_properties', 'sitemap_urls')) {
            Schema::table('seo_properties', function (Blueprint $table): void {
                $table->json('sitemap_urls')->nullable()->after('sitemap_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seo_properties') && Schema::hasColumn('seo_properties', 'sitemap_urls')) {
            Schema::table('seo_properties', function (Blueprint $table): void {
                $table->dropColumn('sitemap_urls');
            });
        }

        Schema::dropIfExists('seo_settings');
    }
};
