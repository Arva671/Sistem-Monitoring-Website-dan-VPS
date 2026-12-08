<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\User;
use App\Models\VpsServer;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardAndVpsUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_analytics_websites_autodetect_and_vps_curve_views_render(): void
    {
        $this->actingAs(User::factory()->create());

        $problemSite = Website::query()->create([
            'name' => 'Portal Klien Utama',
            'url' => 'https://klien.ardatamedia.co.id',
            'tech_stack' => null,
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'live_status' => 'down',
            'http_status' => 502,
        ]);

        ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => $problemSite->id,
            'target_name' => 'klien.ardatamedia.co.id',
            'category' => 'website_down',
            'http_code' => '502 Bad Gateway',
            'initial_url' => 'https://klien.ardatamedia.co.id',
            'technical_log' => 'HTTP/1.1 502 Bad Gateway',
            'ai_summary' => 'Periksa service PHP-FPM dan Nginx pada server origin.',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $vps = VpsServer::query()->create([
            'name' => 'VPS-Core-Ardata-01',
            'ip_address' => '103.145.22.101',
            'agent_endpoint_url' => 'https://103.145.22.101:9100/metrics',
            'threshold_percent' => 85,
            'ram_total_gb' => 4,
            'disk_total_gb' => 5,
            'check_interval_minutes' => 5,
            'is_active' => true,
            'cpu_usage' => 44.5,
            'ram_usage' => 50.0,
            'disk_usage' => 50.0,
            'uptime' => '12 hari 3 jam',
            'status' => 'aman',
            'last_checked_at' => now(),
        ]);

        MonitoringLog::query()->create([
            'target_type' => 'vps',
            'target_id' => $vps->id,
            'target_name' => $vps->name,
            'check_category' => 'vps_agent',
            'status' => 'aman',
            'is_healthy' => true,
            'cpu_usage' => 38.0,
            'ram_usage' => 58.0,
            'disk_usage' => 50.0,
            'summary' => 'CPU 38% • RAM 58% • Disk 50%',
            'checked_at' => now()->subMinutes(10),
        ]);

        MonitoringLog::query()->create([
            'target_type' => 'vps',
            'target_id' => $vps->id,
            'target_name' => $vps->name,
            'check_category' => 'vps_agent',
            'status' => 'aman',
            'is_healthy' => true,
            'cpu_usage' => 44.5,
            'ram_usage' => 62.0,
            'disk_usage' => 51.2,
            'summary' => 'CPU 44.5% • RAM 62% • Disk 51.2%',
            'checked_at' => now()->subMinutes(5),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Statistik Target &amp; Status', false)
            ->assertSee('Detail Masalah &amp; Target', false)
            ->assertSee('Saran AI')
            ->assertSee('Portal Klien Utama')
            ->assertSee('Diagram lingkaran kesehatan server VPS');

        $this->get(route('websites.index'))
            ->assertOk()
            ->assertSee('Auto-Detect / Tidak Tahu');

        $this->get(route('vps.index', ['inspect' => $vps->id]))
            ->assertOk()
            ->assertSee('Detail Pemakaian')
            ->assertSee('Informasi &amp; Konfigurasi Server', false)
            ->assertSee('VPS-Core-Ardata-01')
            ->assertSee('2 GB / 4 GB')
            ->assertSee('2,5 GB / 5 GB')
            ->assertSee('Kapasitas Storage')
            ->assertDontSee('name="ram_total_gb"', false)
            ->assertDontSee('name="disk_total_gb"', false);
    }

    public function test_vps_store_auto_detects_json_and_prometheus_metrics_and_handles_offline_endpoint(): void
    {
        $this->actingAs(User::factory()->create());

        Http::fake([
            'http://127.0.0.1:9001/penuh' => Http::response([
                'ok' => true,
                'data' => [
                    'cpu_percent' => 78.4,
                    'ram_usage' => 84.2,
                    'ram_total_gb' => 8,
                    'ram_used_gb' => 6.74,
                    'ram_free_gb' => 1.26,
                    'disk_usage' => 96.0,
                    'disk_total_gb' => 50,
                    'disk_used_gb' => 48,
                    'disk_free_gb' => 2,
                    'uptime' => '14 hari 6 jam',
                ],
            ], 200),
            'http://127.0.0.2:9100/metrics' => Http::response(implode("\n", [
                '# HELP node_memory_MemTotal_bytes Memory information field MemTotal_bytes.',
                'node_memory_MemTotal_bytes 4294967296',
                'node_memory_MemAvailable_bytes 2147483648',
                'node_filesystem_size_bytes{device="/dev/sda1",fstype="ext4",mountpoint="/"} 53687091200',
                'node_filesystem_avail_bytes{device="/dev/sda1",fstype="ext4",mountpoint="/"} 10737418240',
                'node_load1 0.50',
                'node_cpu_seconds_total{cpu="0",mode="idle"} 12345',
                'node_cpu_seconds_total{cpu="1",mode="idle"} 12345',
            ]), 200, ['Content-Type' => 'text/plain']),
            'http://127.0.0.3:9001/offline' => Http::response('Unavailable', 503),
        ]);

        // 1. Custom JSON endpoint auto-detect on store
        $this->post(route('vps.store'), [
            'name' => 'VPS JSON Dummy',
            'ip_address' => '127.0.0.1',
            'agent_endpoint_url' => 'http://127.0.0.1:9001/penuh',
            'threshold_percent' => 85,
        ])->assertRedirect(route('vps.index'));

        $jsonVps = VpsServer::query()->where('name', 'VPS JSON Dummy')->firstOrFail();
        $this->assertSame(8.0, (float) $jsonVps->ram_total_gb);
        $this->assertSame(6.74, (float) $jsonVps->ram_used_gb);
        $this->assertSame(1.26, (float) $jsonVps->ram_free_gb);
        $this->assertSame(50.0, (float) $jsonVps->disk_total_gb);
        $this->assertSame(48.0, (float) $jsonVps->disk_used_gb);
        $this->assertSame(2.0, (float) $jsonVps->disk_free_gb);
        $this->assertSame('penuh', $jsonVps->status);

        $this->get(route('vps.index', ['inspect' => $jsonVps->id]))
            ->assertOk()
            ->assertSee('84,2%')
            ->assertSee('6,74 GB / 8 GB')
            ->assertSee('48 GB / 50 GB');

        // 2. Prometheus Node Exporter /metrics auto-detect on store
        $this->post(route('vps.store'), [
            'name' => 'VPS Prometheus',
            'ip_address' => '127.0.0.2',
            'agent_endpoint_url' => 'http://127.0.0.2:9100/metrics',
            'threshold_percent' => 85,
        ])->assertRedirect(route('vps.index'));

        $promVps = VpsServer::query()->where('name', 'VPS Prometheus')->firstOrFail();
        $this->assertSame(4.0, (float) $promVps->ram_total_gb);
        $this->assertSame(50.0, (float) $promVps->disk_total_gb);
        $this->assertSame(50.0, (float) $promVps->ram_usage);
        $this->assertSame(80.0, (float) $promVps->disk_usage);
        $this->assertSame('warning', $promVps->status);

        // 3. Offline endpoint on initial store remains pending ("Menunggu Cek")
        $this->post(route('vps.store'), [
            'name' => 'VPS Offline Awal',
            'ip_address' => '127.0.0.3',
            'agent_endpoint_url' => 'http://127.0.0.3:9001/offline',
            'threshold_percent' => 85,
        ])->assertRedirect(route('vps.index'));

        $offlineVps = VpsServer::query()->where('name', 'VPS Offline Awal')->firstOrFail();
        $this->assertSame('pending', $offlineVps->status);
        $this->assertNull($offlineVps->ram_total_gb);
        $this->assertNull($offlineVps->disk_total_gb);
    }
}
