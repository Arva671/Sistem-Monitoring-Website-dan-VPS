<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Services\FonnteService;
use App\Services\WebsiteMonitorService;
use App\Support\MonitorFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAdvancedFeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'deepseek');
        Config::set('services.ai.api_key', 'test-deepseek-key');
        Config::set('services.ai.model', 'deepseek-chat');
        Config::set('services.ai.base_url', 'https://api.deepseek.com/v1');
    }

    public function test_semantic_defacement_is_detected_cached_and_logged_during_website_check(): void
    {
        $website = Website::query()->create([
            'name' => 'Portal Klien Resmi',
            'url' => 'https://klien-defaced.example.test',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'is_maintenance' => false,
        ]);

        $defacedHtml = '<html><head><title>Promo Gacor Hari Ini</title></head><body><h1>Daftar Situs Slot Online Maxwin 2026 Deposit Pulsa Tanpa Potongan</h1><p>Link alternatif resmi toto togel bonus new member 100% langsung cair.</p></body></html>';

        $aiCallCount = 0;
        Http::fake([
            'https://klien-defaced.example.test*' => Http::response($defacedHtml, 200, ['Content-Type' => 'text/html']),
            'https://api.deepseek.com/*' => function () use (&$aiCallCount) {
                $aiCallCount++;

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'is_suspicious' => true,
                                'category' => 'judi_slot',
                                'confidence' => 'high',
                                'reason' => 'Halaman menampilkan promosi slot online dan togel yang tidak sesuai dengan portal klien resmi.',
                                'advice' => 'Periksa file index.php serta direktori tema untuk menghapus injeksi konten judi.',
                            ]),
                        ],
                    ]],
                ], 200);
            },
        ]);

        $service = app(WebsiteMonitorService::class);
        $checkedFirst = $service->checkWebsite($website);

        $this->assertSame('down', $checkedFirst->live_status);
        $this->assertSame('invalid', $checkedFirst->content_status);
        $this->assertSame(1, $aiCallCount);

        $incident = ErrorLog::query()
            ->where('target_type', 'website')
            ->where('target_id', $website->id)
            ->where('category', 'content_defaced')
            ->first();

        $this->assertNotNull($incident);
        $this->assertSame('unresolved', $incident->status);
        $this->assertStringContainsString('Injeksi Judi / Slot Online', (string) $incident->ai_summary);
        $this->assertNotNull($incident->ai_analyzed_at);

        // Second check with unchanged HTML must reuse SHA1 cache and avoid calling DeepSeek again
        $checkedSecond = $service->checkWebsite($checkedFirst);
        $this->assertSame('down', $checkedSecond->live_status);
        $this->assertSame(1, $aiCallCount);
    }

    public function test_on_demand_defacement_scan_detects_and_recovers_website_status(): void
    {
        $website = Website::query()->create([
            'name' => 'PT Ardata Media',
            'url' => 'https://ardata-scan.example.test',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'is_maintenance' => false,
        ]);

        $hackedHtml = '<html><head><title>Hacked by AnonTeam</title></head><body><h1>Hacked by CyberDefacer Indonesia — System Owned</h1><p>Admin fix your security holes immediately.</p></body></html>';
        $cleanHtml = '<html><head><title>PT Ardata Media</title></head><body><h1>Jasa Pengembangan Software & Cloud Semarang</h1><p>Solusi sistem informasi profesional untuk bisnis Anda.</p></body></html>';

        $websiteCalls = 0;
        $aiCalls = 0;
        Http::fake([
            'https://ardata-scan.example.test*' => function () use (&$websiteCalls, $hackedHtml, $cleanHtml) {
                $websiteCalls++;

                return $websiteCalls === 1
                    ? Http::response($hackedHtml, 200, ['Content-Type' => 'text/html'])
                    : Http::response($cleanHtml, 200, ['Content-Type' => 'text/html']);
            },
            'https://api.deepseek.com/*' => function () use (&$aiCalls) {
                $aiCalls++;

                $payload = $aiCalls === 1
                    ? [
                        'is_suspicious' => true,
                        'category' => 'deface',
                        'confidence' => 'high',
                        'reason' => 'Teks halaman berisi pesan pengambilalihan oleh peretas (Hacked by AnonTeam).',
                        'advice' => 'Pulihkan index.html dari backup bersih dan tutup celah upload file.',
                    ]
                    : [
                        'is_suspicious' => false,
                        'category' => 'clean',
                        'confidence' => 'high',
                        'reason' => 'Konten halaman menampilkan profil perusahaan IT secara normal dan aman.',
                        'advice' => '',
                    ];

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode($payload),
                        ],
                    ]],
                ], 200);
            },
        ]);

        // 1st scan: hacked HTML -> creates content_defaced incident
        $firstResponse = $this->postJson(route('websites.check-defacement', $website));
        $firstResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_suspicious', true)
            ->assertJsonPath('category', 'deface');

        $this->assertDatabaseHas('error_logs', [
            'target_id' => $website->id,
            'category' => 'content_defaced',
            'status' => 'unresolved',
        ]);

        // 2nd scan: cleaned HTML -> resolves content_defaced & restores online
        $secondResponse = $this->postJson(route('websites.check-defacement', $website));
        $secondResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_suspicious', false)
            ->assertJsonPath('category', 'clean');

        $this->assertDatabaseHas('error_logs', [
            'target_id' => $website->id,
            'category' => 'content_defaced',
            'status' => 'resolved',
        ]);

        $website->refresh();
        $this->assertSame('online', $website->live_status);
        $this->assertSame('valid', $website->content_status);
    }

    public function test_cross_target_correlation_requires_multiple_incidents_and_caches_ai_diagnosis(): void
    {
        Http::fake([
            'https://api.deepseek.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'has_correlation' => true,
                            'title' => 'Lonjakan Beban VPS Node 01 Menumbangkan Dua Web Klien',
                            'root_cause' => 'Web Klien A (504) dan Web Klien B (502) gagal bersamaan karena VPS Node 01 mengalami kehabisan CPU (98%) dan RAM (95,5%).',
                            'priority_steps' => [
                                'SSH ke VPS Node 01 dan jalankan htop untuk cek proses PHP-FPM/MySQL paling berat.',
                                'Restart service php-fpm atau nginx serta periksa lonjakan trafik tidak wajar.',
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        // With 0 or 1 active incident, AI endpoint must not be called
        $emptyRes = $this->postJson(route('dashboard.correlate'));
        $emptyRes->assertOk()
            ->assertJsonPath('has_correlation', false)
            ->assertJsonPath('active_count', 0);

        Http::assertNothingSent();

        // Create 2 simultaneous website incidents + 1 critical VPS
        $webA = Website::query()->create([
            'name' => 'Web Klien A',
            'url' => 'https://klien-a.example.test',
            'check_category' => 'live_only',
            'live_status' => 'down',
        ]);
        $webB = Website::query()->create([
            'name' => 'Web Klien B',
            'url' => 'https://klien-b.example.test',
            'check_category' => 'live_only',
            'live_status' => 'down',
        ]);
        $vps = VpsServer::query()->create([
            'name' => 'VPS Node 01',
            'ip_address' => '103.10.20.30',
            'agent_endpoint_url' => 'https://vps01.example.test/status.php',
            'cpu_usage' => 98.0,
            'ram_usage' => 95.5,
            'disk_usage' => 70.0,
            'threshold_percent' => 85,
            'status' => 'penuh',
        ]);

        $logs = collect([
            ErrorLog::query()->create([
                'target_type' => 'website',
                'target_id' => $webA->id,
                'target_name' => 'Web Klien A',
                'category' => 'website_down',
                'fingerprint' => ErrorLog::makeFingerprint('website', $webA->id, 'website_down'),
                'http_code' => '504 Gateway Timeout',
                'technical_log' => 'GET / HTTP/1.1 -> HTTP 504 Upstream timed out',
                'status' => 'unresolved',
                'occurrence_count' => 2,
                'occurred_at' => now(),
                'last_occurred_at' => now(),
            ]),
            ErrorLog::query()->create([
                'target_type' => 'website',
                'target_id' => $webB->id,
                'target_name' => 'Web Klien B',
                'category' => 'website_down',
                'fingerprint' => ErrorLog::makeFingerprint('website', $webB->id, 'website_down'),
                'http_code' => '502 Bad Gateway',
                'technical_log' => 'GET / HTTP/1.1 -> HTTP 502 Bad Gateway',
                'status' => 'unresolved',
                'occurrence_count' => 2,
                'occurred_at' => now(),
                'last_occurred_at' => now(),
            ]),
            ErrorLog::query()->create([
                'target_type' => 'vps',
                'target_id' => $vps->id,
                'target_name' => 'VPS Node 01',
                'category' => 'vps_resource_full',
                'fingerprint' => ErrorLog::makeFingerprint('vps', $vps->id, 'vps_resource_full'),
                'http_code' => null,
                'technical_log' => 'CPU 98.0%, RAM 95.5% melewati threshold 85%',
                'status' => 'unresolved',
                'occurrence_count' => 3,
                'occurred_at' => now(),
                'last_occurred_at' => now(),
            ]),
        ]);

        $res = $this->postJson(route('dashboard.correlate'));
        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_correlation', true)
            ->assertJsonPath('active_count', 3)
            ->assertJsonPath('title', 'Lonjakan Beban VPS Node 01 Menumbangkan Dua Web Klien');

        // Dashboard renders cached correlation on page load without calling DeepSeek again
        $dashboardRes = $this->get(route('dashboard'));
        $dashboardRes->assertOk();
        $dashboardRes->assertSee('Korelasi Insiden Lintas Target (AI)');
        $dashboardRes->assertSee('Lonjakan Beban VPS Node 01 Menumbangkan Dua Web Klien');

        // WhatsApp recap includes the cached correlation insight
        $recap = app(FonnteService::class)->buildRecapMessage($logs, now()->subHours(3), now(), 3);
        $this->assertStringContainsString('Analisa Korelasi AI: Lonjakan Beban VPS Node 01 Menumbangkan Dua Web Klien', $recap);

        Http::assertSentCount(1);
    }

    public function test_content_defaced_category_metadata_and_whatsapp_message_formatting(): void
    {
        $meta = MonitorFormat::categoryMeta('content_defaced', 'log');
        $this->assertSame('Indikasi Defacement / Spam (AI)', $meta['label']);
        $this->assertSame('tone-danger', $meta['tone']);

        $log = new ErrorLog([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'klien.ardatamedia.co.id',
            'category' => 'content_defaced',
            'http_code' => '200 OK (Defaced)',
            'initial_url' => 'https://klien.ardatamedia.co.id',
            'ai_summary' => "**Kemungkinan Penyebab:** Injeksi teks judi online pada halaman utama.\n**Langkah Perbaikan:**\n1. Hapus script asing.",
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $message = app(FonnteService::class)->buildIncidentMessage($log);
        $this->assertStringContainsString('Indikasi Defacement / Konten Ilegal (Deteksi AI)', $message);
        $this->assertStringContainsString('Analisa AI:', $message);
    }
}
