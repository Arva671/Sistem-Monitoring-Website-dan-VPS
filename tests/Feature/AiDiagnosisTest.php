<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\Website;
use App\Models\WhatsappSetting;
use App\Services\AiDiagnosisService;
use App\Services\IncidentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_diagnosis_analyzes_with_gemini_includes_telemetry_and_caches_result(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'gemini');
        Config::set('services.ai.api_key', 'test-gemini-key');
        Config::set('services.ai.model', 'gemini-2.5-flash');

        $website = Website::query()->create([
            'name' => 'Portal Ardata',
            'url' => 'https://portal.ardatamedia.co.id',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
        ]);

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => 'portal.ardatamedia.co.id',
            'check_category' => 'live_only',
            'status' => 'down',
            'is_healthy' => false,
            'http_status' => 502,
            'summary' => 'Website bermasalah (HTTP 502)',
            'checked_at' => now()->subMinutes(5),
        ]);

        $errorLog = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => 'portal.ardatamedia.co.id',
            'category' => 'website_down',
            'http_code' => '502 Bad Gateway',
            'initial_url' => 'https://portal.ardatamedia.co.id',
            'technical_log' => "GET / HTTP/1.1\nHTTP/1.1 502 Bad Gateway",
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => "Penyebab Kemungkinan:\nLayanan upstream PHP-FPM atau backend aplikasi tidak merespons reverse proxy Nginx.\n\nLangkah Perbaikan Cepat:\n1. Cek status service PHP-FPM dan Nginx di server.\n2. Periksa log error Nginx (/var/log/nginx/error.log).",
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(AiDiagnosisService::class);
        $first = $service->analyzeIncident($errorLog);

        $this->assertTrue($first['success']);
        $this->assertFalse($first['cached']);
        $this->assertStringContainsString('Penyebab Kemungkinan:', (string) $first['summary']);

        $errorLog->refresh();
        $this->assertNotNull($errorLog->ai_summary);
        $this->assertNotNull($errorLog->ai_analyzed_at);

        Http::assertSent(function ($request): bool {
            $promptText = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

            return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && str_contains($promptText, '502 Bad Gateway')
                && str_contains($promptText, 'Website bermasalah (HTTP 502)');
        });

        // Second call must use DB cache and NOT trigger another external API call
        $second = $service->analyzeIncident($errorLog);
        $this->assertTrue($second['success']);
        $this->assertTrue($second['cached']);
        Http::assertSentCount(1);
    }

    public function test_ai_diagnosis_supports_openai_compatible_provider(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'openai');
        Config::set('services.ai.api_key', 'test-openai-key');
        Config::set('services.ai.model', 'gpt-4o-mini');
        Config::set('services.ai.base_url', '');

        $errorLog = ErrorLog::query()->create([
            'target_type' => 'vps',
            'target_id' => 1,
            'target_name' => 'VPS-Prod-01',
            'category' => 'vps_resource_full',
            'http_code' => 'N/A',
            'technical_log' => 'CPU Usage: 96.0% • RAM Usage: 88.0% • Disk Storage: 70.0%',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => "Penyebab Kemungkinan:\nLonjakan proses CPU melebihi kapasitas normal.\n\nLangkah Perbaikan Cepat:\n1. Jalankan htop untuk cek proses tertinggi.",
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = app(AiDiagnosisService::class)->analyzeIncident($errorLog);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('htop', (string) $result['summary']);
        Http::assertSentCount(1);
    }

    public function test_incident_creation_runs_ai_and_includes_summary_in_fonnte_alert(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'gemini');
        Config::set('services.ai.api_key', 'test-gemini-key');

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '6281234567890',
            'is_active' => true,
            'trigger_website_down' => true,
            'trigger_redirect' => true,
            'trigger_login_failed' => true,
            'trigger_vps_full' => true,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => true,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => "Penyebab Kemungkinan:\nDomain mengarah ke URL asing karena konfigurasi redirect.\n\nLangkah Perbaikan Cepat:\n1. Periksa .htaccess dan plugin WordPress."],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $log = app(IncidentService::class)->recordOrUpdateIncident('website', 10, 'ardatamedia.co.id', [
            'category' => 'redirect_detected',
            'http_code' => '302 Found',
            'initial_url' => 'https://ardatamedia.co.id',
            'redirect_url' => 'https://domain-asing.xyz',
            'technical_log' => "GET / HTTP/1.1\nHTTP/1.1 302 Found\nLocation: https://domain-asing.xyz",
        ]);

        $this->assertNotNull($log->ai_summary);
        $this->assertTrue((bool) $log->wa_sent);

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.fonnte.com/send') {
                return false;
            }

            $msg = (string) ($request->data()['message'] ?? '');

            return str_contains($msg, 'Analisa AI:')
                && str_contains($msg, 'Periksa .htaccess');
        });
    }

    public function test_missing_api_key_does_not_break_incident_recording(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.api_key', '');

        Http::fake();

        $log = app(IncidentService::class)->recordOrUpdateIncident('website', 11, 'example.co.id', [
            'category' => 'website_down',
            'http_code' => '500 Internal Server Error',
            'initial_url' => 'https://example.co.id',
            'technical_log' => 'HTTP/1.1 500 Internal Server Error',
        ]);

        $this->assertNull($log->ai_summary);
        $this->assertNull($log->ai_analyzed_at);
        Http::assertNothingSent();
    }

    public function test_analyze_endpoint_updates_error_log_and_logs_page_renders_ai_drawer(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'gemini');
        Config::set('services.ai.api_key', 'test-gemini-key');

        $errorLog = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'app.ardatamedia.co.id',
            'category' => 'login_failed',
            'http_code' => '500 Internal Server Error',
            'initial_url' => 'https://app.ardatamedia.co.id/api/login',
            'technical_log' => 'POST /api/login HTTP/1.1 — 500 Internal Server Error',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => "Penyebab Kemungkinan:\nDatabase tidak dapat dijangkau oleh endpoint login.\n\nLangkah Perbaikan Cepat:\n1. Cek koneksi database di .env dan log Laravel."],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson(route('logs.analyze', $errorLog), ['force' => true]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('log.id', $errorLog->id);

        $this->assertStringContainsString('Database tidak dapat dijangkau', (string) $response->json('log.ai_summary'));

        $this->get(route('logs.index', ['inspect' => $errorLog->id]))
            ->assertOk()
            ->assertSee('Diagnosa AI Otomatis');
    }
}
