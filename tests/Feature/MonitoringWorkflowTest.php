<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Models\WhatsappSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MonitoringWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_resource_pages_render_without_errors(): void
    {
        $this->get('/')->assertOk();
        $this->get('/websites')->assertOk();
        $this->get('/vps')->assertOk();
        $this->get('/logs')->assertOk();
        $this->get('/whatsapp')->assertOk();
    }

    public function test_website_can_be_created_without_tech_stack_and_checked_for_redirect_and_recovery(): void
    {
        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-token-1234',
            'target_recipient' => '6281234567890',
            'is_active' => true,
            'trigger_website_down' => true,
            'trigger_redirect' => true,
            'trigger_login_failed' => true,
            'trigger_vps_full' => true,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => true,
        ]);

        $response = $this->post('/websites', [
            'name' => 'Company Profile Ardata',
            'url' => 'https://ardatamedia.co.id',
            'tech_stack' => '',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
        ]);

        $response->assertRedirect('/websites');

        $website = Website::query()->firstOrFail();
        $this->assertNull($website->tech_stack);

        // Run 1: foreign redirect detected -> incident created + WA sent once
        Http::fake([
            'https://ardatamedia.co.id*' => Http::response('', 302, [
                'Location' => 'https://domain-asing.xyz/promo',
            ]),
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'sent'], 200),
        ]);

        $this->artisan('monitor:run', ['--website' => $website->id])->assertExitCode(0);

        $website->refresh();
        $this->assertSame('redirect', $website->live_status);
        $this->assertSame('https://domain-asing.xyz/promo', $website->redirect_target_url);
        $this->assertSame(1, $website->consecutive_failures);
        $this->assertSame(1, ErrorLog::query()->where('status', 'unresolved')->count());
        $this->assertSame(1, MonitoringLog::query()->where('target_type', 'website')->count());
        $this->assertSame(0, AlertHistory::query()->where('alert_type', 'incident')->count());

        // Run 2: same redirect -> deduplicated ErrorLog, still no immediate WA alert
        $this->artisan('monitor:run', ['--website' => $website->id, '--force' => true])->assertExitCode(0);

        $log = ErrorLog::query()->firstOrFail();
        $this->assertSame(2, $log->occurrence_count);
        $this->assertSame(1, ErrorLog::query()->count());
        $this->assertSame(0, AlertHistory::query()->where('alert_type', 'incident')->count());

        // Run 3: website recovers with WordPress HTML -> auto-detected stack, resolved log, no individual recovery spam
        Http::swap(new Factory);
        Http::fake([
            'https://ardatamedia.co.id*' => Http::response(
                '<html><head><link rel="stylesheet" href="/wp-content/themes/ardata/style.css"></head><body>PT Ardata Media</body></html>',
                200
            ),
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $this->artisan('monitor:run', ['--website' => $website->id, '--force' => true])->assertExitCode(0);

        $website->refresh();
        $log->refresh();
        $this->assertSame('online', $website->live_status);
        $this->assertSame('WordPress', $website->tech_stack);
        $this->assertSame(0, $website->consecutive_failures);
        $this->assertSame('resolved', $log->status);
        $this->assertNotNull($log->resolved_at);
        $this->assertSame(0, AlertHistory::query()->where('alert_type', 'recovery')->count());

        // Run 4: 3-hour WhatsApp recap sends 1 consolidated recap message
        $this->artisan('monitor:whatsapp-recap')->assertExitCode(0);

        $log->refresh();
        $this->assertTrue((bool) $log->wa_sent);
        $this->assertSame(1, AlertHistory::query()->where('alert_type', 'recap')->where('is_success', true)->count());
    }

    public function test_vps_threshold_check_records_telemetry_and_incident(): void
    {
        $vps = VpsServer::query()->create([
            'name' => 'VPS-Client-Web-02',
            'ip_address' => '103.145.22.108',
            'agent_endpoint_url' => 'http://103.145.22.108/status.php',
            'threshold_percent' => 85,
            'check_interval_minutes' => 5,
            'is_active' => true,
        ]);

        Http::fake([
            'http://103.145.22.108/status.php' => Http::response([
                'cpu_usage' => 68,
                'ram_usage' => 84,
                'disk_usage' => 92,
                'uptime' => '18 hari 4 jam',
            ], 200),
        ]);

        $this->artisan('monitor:run', ['--type' => 'vps', '--force' => true])->assertExitCode(0);

        $vps->refresh();
        $this->assertSame('penuh', $vps->status);
        $this->assertSame(92.0, $vps->disk_usage);
        $this->assertSame(1, MonitoringLog::query()->where('target_type', 'vps')->count());
        $this->assertSame(1, ErrorLog::query()->where('category', 'vps_resource_full')->count());
    }
}
