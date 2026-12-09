<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_properties', function (Blueprint $table): void {
            $table->boolean('monitor_cwv')->default(false);
            $table->string('robots_txt_hash', 64)->nullable();
            $table->json('robots_txt_snapshot')->nullable();
            $table->timestamp('robots_checked_at')->nullable();
            $table->timestamp('last_gsc_synced_at')->nullable();
            $table->timestamp('last_cwv_checked_at')->nullable();
        });

        Schema::table('seo_urls', function (Blueprint $table): void {
            $table->string('sitemap_lastmod', 64)->nullable();
            $table->string('sitemap_priority', 16)->nullable();
            $table->boolean('is_removed_from_sitemap')->default(false);
            $table->string('meta_title', 255)->nullable();
            $table->integer('title_length')->default(0);
            $table->text('meta_description')->nullable();
            $table->integer('description_length')->default(0);
            $table->json('redirect_chain')->nullable();
            $table->string('http_canonical_url', 500)->nullable();
            $table->string('header_robots', 255)->nullable();

            $table->index(['seo_property_id', 'is_removed_from_sitemap']);
        });

        Schema::table('seo_index_checks', function (Blueprint $table): void {
            $table->string('canonical_status', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seo_index_checks', function (Blueprint $table): void {
            $table->dropColumn('canonical_status');
        });

        Schema::table('seo_urls', function (Blueprint $table): void {
            $table->dropIndex(['seo_property_id', 'is_removed_from_sitemap']);
            $table->dropColumn([
                'sitemap_lastmod',
                'sitemap_priority',
                'is_removed_from_sitemap',
                'meta_title',
                'title_length',
                'meta_description',
                'description_length',
                'redirect_chain',
                'http_canonical_url',
                'header_robots',
            ]);
        });

        Schema::table('seo_properties', function (Blueprint $table): void {
            $table->dropColumn([
                'monitor_cwv',
                'robots_txt_hash',
                'robots_txt_snapshot',
                'robots_checked_at',
                'last_gsc_synced_at',
                'last_cwv_checked_at',
            ]);
        });
    }
};
