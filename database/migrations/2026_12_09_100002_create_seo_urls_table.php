<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_urls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seo_property_id')
                ->constrained('seo_properties')
                ->cascadeOnDelete();
            $table->string('url', 500);
            $table->char('url_hash', 64);
            $table->string('source', 20)->default('manual'); // manual | sitemap | csv
            $table->string('index_status', 30)->default('pending'); // pending | indexed | not_indexed_yet | blocked_technical | deindexed
            $table->string('last_verdict', 40)->nullable();
            $table->string('coverage_state', 150)->nullable();
            $table->integer('http_status')->nullable();
            $table->boolean('is_indexable')->default(true);
            $table->string('blocking_reason', 255)->nullable();
            $table->string('canonical_url', 500)->nullable();
            $table->boolean('in_sitemap')->default(false);
            $table->timestamp('first_indexed_at')->nullable();
            $table->timestamp('last_crawl_time')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['seo_property_id', 'url_hash']);
            $table->index('seo_property_id');
            $table->index('url');
            $table->index('index_status');
            $table->index('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_urls');
    }
};
