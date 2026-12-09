<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Services\AiDiagnosisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    public function test_deepseek_diagnosis_includes_telemetry_and_caches_identical_incidents(): void
    {
        Cache::flush();

        config()->set('services.ai.enabled', true);
        config()->set('services.ai.provider', 'deepseek');
        config()->set('services.ai.api_key', 'test-deepseek-key');
        config()->set('services.ai.model', 'deepseek-chat');
        config()->set('services.ai.base_url', '');

        Http::fake([
            'https://api.deepseek.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => "Penyebab Kemungkinan:\nServer origin mengembalikan HTTP 502 karena PHP-FPM berhenti.\n\nLangkah Perbaikan Cepat:\n1. Cek status php-fpm.\n2. Restart layanan nginx dan php-fpm.",
                        ],
                    ],
                ],
            ], 200),
        ]);

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => 10,
            'target_name' => 'ardata.example.com',
            'check_category' => 'live_only',
            'status' => 'down',
            'is_healthy' => false,
            'http_status' => 502,
            'response_time_ms' => 1200,
            'summary' => 'Website bermasalah (HTTP 502)',
            'checked_at' => now(),
        ]);

        $log1 = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => 10,
            'target_name' => 'ardata.example.com',
            'category' => 'website_down',
            'fingerprint' => ErrorLog::makeFingerprint('website', 10, 'website_down'),
            'http_code' => '502 Bad Gateway',
            'response_time_ms' => 1200,
            'initial_url' => 'https://ardata.example.com',
            'technical_log' => 'HTTP/1.1 502 Bad Gateway',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $service = app(AiDiagnosisService::class);
        $this->assertSame('AI DeepSeek', $service->activeProviderLabel());

        $first = $service->analyzeIncident($log1);
        $this->assertTrue($first['success']);
        $this->assertFalse($first['cached']);
        $this->assertStringContainsString('PHP-FPM', (string) $first['summary']);

        // Identical error on another target should reuse 6h cache without calling DeepSeek API again
        $log2 = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => 11,
            'target_name' => 'other.example.com',
            'category' => 'website_down',
            'fingerprint' => ErrorLog::makeFingerprint('website', 11, 'website_down'),
            'http_code' => '502 Bad Gateway',
            'response_time_ms' => 1150,
            'initial_url' => 'https://other.example.com',
            'technical_log' => 'HTTP/1.1 502 Bad Gateway',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $second = $service->analyzeIncident($log2);
        $this->assertTrue($second['success']);
        $this->assertTrue($second['cached']);

        Http::assertSentCount(1);
    }

    public function test_vps_check_skips_deepseek_api_when_metrics_are_healthy(): void
    {
        config()->set('services.ai.enabled', true);
        config()->set('services.ai.api_key', 'test-deepseek-key');

        Http::fake();

        $service = app(AiDiagnosisService::class);
        $result = $service->analyzeVpsCheck('VPS Dummy 2', '127.0.0.1', 24.5, 35.0, 28.0, 80, '32 hari');

        $this->assertIsArray($result);
        $this->assertSame('aman', $result['status']);
        Http::assertNothingSent();
    }

    public function test_analyze_endpoint_updates_error_log_with_deepseek(): void
    {
        Cache::flush();

        config()->set('services.ai.enabled', true);
        config()->set('services.ai.provider', 'deepseek');
        config()->set('services.ai.api_key', 'test-deepseek-key');
        config()->set('services.ai.model', 'deepseek-chat');
        config()->set('services.ai.base_url', '');

        Http::fake([
            'https://api.deepseek.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => "Penyebab Kemungkinan:\nDisk VPS penuh.\n\nLangkah Perbaikan Cepat:\n1. Bersihkan file log lama.",
                        ],
                    ],
                ],
            ], 200),
        ]);

        $log = ErrorLog::query()->create([
            'target_type' => 'vps',
            'target_id' => 1,
            'target_name' => 'VPS Dummy 1',
            'category' => 'vps_resource_full',
            'fingerprint' => ErrorLog::makeFingerprint('vps', 1, 'vps_resource_full'),
            'http_code' => 'N/A',
            'response_time_ms' => 150,
            'initial_url' => 'http://127.0.0.1:9001/penuh',
            'technical_log' => 'Disk Storage: 96.0%',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $this->postJson(route('logs.analyze', $log))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertStringContainsString('Disk VPS penuh', (string) $log->fresh()->ai_summary);
    }
}
