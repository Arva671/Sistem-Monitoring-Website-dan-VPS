<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_cwv_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seo_property_id')
                ->constrained('seo_properties')
                ->cascadeOnDelete();
            $table->string('strategy', 16); // mobile | desktop
            $table->string('target_url', 500);
            $table->integer('performance_score')->nullable();
            $table->float('lcp_ms')->nullable();
            $table->float('inp_ms')->nullable();
            $table->float('cls_score')->nullable();
            $table->float('fcp_ms')->nullable();
            $table->float('ttfb_ms')->nullable();
            $table->string('data_source', 24)->default('field_and_lab');
            $table->string('overall_status', 32)->default('error'); // good | needs_improvement | poor | error | unconfigured
            $table->json('raw_metrics')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index('seo_property_id');
            $table->index(['seo_property_id', 'strategy', 'checked_at']);
            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_cwv_checks');
    }
};
