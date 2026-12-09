<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_index_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seo_url_id')
                ->constrained('seo_urls')
                ->cascadeOnDelete();
            $table->string('method_used', 20); // gsc_api | serper | technical_only
            $table->string('index_status', 30);
            $table->integer('http_status')->nullable();
            $table->boolean('is_indexable')->default(true);
            $table->boolean('robots_allowed')->default(true);
            $table->boolean('has_noindex')->default(false);
            $table->boolean('canonical_matches')->default(true);
            $table->string('coverage_state', 150)->nullable();
            $table->text('diagnosis_summary');
            $table->text('recommended_action');
            $table->json('raw_meta')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index('seo_url_id');
            $table->index(['seo_url_id', 'checked_at']);
            $table->index('index_status');
            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_index_checks');
    }
};
