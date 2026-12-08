<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\ErrorLog;
use App\Models\WhatsappSetting;
use App\Services\FonnteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappIntegrationUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_page_displays_recent_bot_chat_history_without_toggle_or_static_tabs(): void
    {
        WhatsappSetting::query()->create([
            'fonnte_token' => 'token-valid-1234',
            'target_recipient' => '6281234567890',
            'is_active' => true,
        ]);

        AlertHistory::query()->create([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'ardatamedia.co.id',
            'alert_type' => 'incident',
            'channel' => 'fonnte',
            'recipient' => '6281234567890',
            'message' => "[PERINGATAN SISTEM — PT ARDATA MEDIA]\n\nStatus: Website tidak dapat diakses\nTarget: https://ardatamedia.co.id",
            'is_success' => true,
            'http_status' => 200,
            'sent_at' => now(),
        ]);

        $response = $this->get(route('whatsapp.index'));

        $response->assertOk()
            ->assertSee('Riwayat Chat Terakhir Bot')
            ->assertSee('https://ardatamedia.co.id')
            ->assertDontSee('Aktifkan Notifikasi Otomatis WhatsApp')
            ->assertDontSee('VPS Penuh');
    }

    public function test_whatsapp_alerts_send_automatically_and_token_can_replace_unreadable_ciphertext(): void
    {
        DB::table('whatsapp_settings')->insert([
            'fonnte_token' => 'invalid-ciphertext-from-other-app-key',
            'target_recipient' => '6281234567890',
            'is_active' => false,
            'trigger_website_down' => true,
            'trigger_redirect' => true,
            'trigger_login_failed' => true,
            'trigger_vps_full' => true,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Page must load cleanly without DecryptException
        $this->get(route('whatsapp.index'))->assertOk();

        // User saves a new token via UI form -> is_active automatically stays true
        $this->put(route('whatsapp.update'), [
            'fonnte_token' => 'new-ui-fonnte-token-9999',
            'target_recipient' => '6281234567890',
            'trigger_website_down' => '1',
            'trigger_redirect' => '1',
            'trigger_login_failed' => '1',
            'trigger_vps_full' => '1',
        ])->assertRedirect(route('whatsapp.index'));

        $setting = WhatsappSetting::current();
        $this->assertTrue((bool) $setting->is_active);
        $this->assertSame('new-ui-fonnte-token-9999', $setting->safeFonnteToken());

        // Even if DB had is_active = false, alerts still send automatically when token & recipient exist
        DB::table('whatsapp_settings')->update(['is_active' => false]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $log = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'ardatamedia.co.id',
            'category' => 'website_down',
            'http_code' => '500 Internal Server Error',
            'initial_url' => 'https://ardatamedia.co.id',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $dispatch = app(FonnteService::class)->sendIncidentAlert($log, respectCooldown: false);
        $this->assertTrue($dispatch['sent']);
    }
}

