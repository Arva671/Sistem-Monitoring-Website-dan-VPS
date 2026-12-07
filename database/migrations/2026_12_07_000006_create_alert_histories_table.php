<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('error_log_id')
                ->nullable()
                ->constrained('error_logs')
                ->nullOnDelete();
            $table->string('target_type', 20); // website | vps | system
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_name');
            $table->string('alert_type', 20); // incident | recovery | test
            $table->string('channel', 30)->default('fonnte');
            $table->string('recipient', 120);
            $table->text('message');
            $table->boolean('is_success')->default(false);
            $table->integer('http_status')->nullable();
            $table->json('provider_response')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->index(['target_type', 'target_id', 'sent_at']);
            $table->index('alert_type');
            $table->index('is_success');
            $table->index('sent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_histories');
    }
};
