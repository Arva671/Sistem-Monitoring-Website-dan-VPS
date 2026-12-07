<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_settings', function (Blueprint $table): void {
            $table->id();
            $table->text('fonnte_token')->nullable(); // encrypted cast
            $table->string('target_recipient')->nullable();
            $table->boolean('is_active')->default(false);
            $table->boolean('trigger_website_down')->default(true);
            $table->boolean('trigger_redirect')->default(true);
            $table->boolean('trigger_login_failed')->default(true);
            $table->boolean('trigger_vps_full')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_settings');
    }
};
