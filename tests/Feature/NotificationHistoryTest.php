<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\MonitoringLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_page_renders_alert_histories_and_filters(): void
    {
        AlertHistory::query()->create([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'ardatamedia.co.id',
            'alert_type' => 'incident',
            'channel' => 'fonnte',
            'recipient' => '6281234567890',
            'message' => 'Website ardatamedia.co.id tidak dapat diakses',
            'is_success' => true,
            'http_status' => 200,
            'sent_at' => now()->subMinutes(5),
        ]);

        AlertHistory::query()->create([
            'target_type' => 'system',
            'target_id' => null,
            'target_name' => 'Gateway Fonnte',
            'alert_type' => 'test',
            'channel' => 'fonnte',
            'recipient' => '6281234567890',
            'message' => 'Uji Coba Gateway gagal',
            'is_success' => false,
            'http_status' => 401,
            'error_message' => 'Invalid token',
            'sent_at' => now(),
        ]);

        $this->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Riwayat Notifikasi')
            ->assertSee('notif-dock')
            ->assertSee('ardatamedia.co.id')
            ->assertSee('Gateway Fonnte');

        $filtered = $this->get(route('notifications.index', ['delivery' => 'failed']));
        $filtered->assertOk()
            ->assertViewHas('alerts', fn (array $alerts): bool => count($alerts) === 1 && $alerts[0]['target_name'] === 'Gateway Fonnte');
    }

    public function test_notifications_page_checks_tab_renders_automated_monitoring_logs(): void
    {
        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => 1,
            'target_name' => 'portal.ardatamedia.co.id',
            'check_category' => 'live_only',
            'status' => 'online',
            'is_healthy' => true,
            'http_status' => 200,
            'response_time_ms' => 180,
            'summary' => 'Website normal (HTTP 200 • 180 ms)',
            'checked_at' => now(),
        ]);

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => 2,
            'target_name' => 'down.ardatamedia.co.id',
            'check_category' => 'live_only',
            'status' => 'down',
            'is_healthy' => false,
            'http_status' => 503,
            'response_time_ms' => 420,
            'summary' => 'Website bermasalah (HTTP 503)',
            'checked_at' => now(),
        ]);

        $filtered = $this->get(route('notifications.index', ['tab' => 'checks', 'health' => 'problem']));
        $filtered->assertOk()
            ->assertViewHas('checks', fn (array $checks): bool => count($checks) === 1 && $checks[0]['target_name'] === 'down.ardatamedia.co.id');
    }
}
