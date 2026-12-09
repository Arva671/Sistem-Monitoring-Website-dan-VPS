<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_properties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('website_id')
                ->nullable()
                ->constrained('websites')
                ->nullOnDelete();
            $table->string('name', 120);
            $table->string('base_url', 255);
            $table->string('gsc_site_url', 255)->nullable();
            $table->string('sitemap_url', 255)->nullable();
            $table->string('preferred_method', 20)->default('auto'); // auto | gsc_api | serper
            $table->text('gsc_service_account_json')->nullable(); // encrypted cast
            $table->boolean('is_active')->default(true);
            $table->integer('check_interval_minutes')->default(1440);
            $table->integer('daily_gsc_quota_used')->default(0);
            $table->date('quota_reset_date')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index('website_id');
            $table->index('is_active');
            $table->index('preferred_method');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_properties');
    }
};
