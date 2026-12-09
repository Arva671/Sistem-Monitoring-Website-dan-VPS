<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_gsc_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seo_property_id')
                ->constrained('seo_properties')
                ->cascadeOnDelete();
            $table->date('metric_date');
            $table->integer('clicks')->default(0);
            $table->integer('impressions')->default(0);
            $table->float('ctr')->default(0);
            $table->float('position')->default(0);
            $table->timestamps();

            $table->unique(['seo_property_id', 'metric_date']);
            $table->index(['seo_property_id', 'metric_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_gsc_daily_metrics');
    }
};
