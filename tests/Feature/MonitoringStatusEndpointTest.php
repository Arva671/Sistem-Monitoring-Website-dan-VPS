<?php

namespace Tests\Feature;

use App\Models\VpsServer;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitoringStatusEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_status_endpoint_returns_latest_check_and_summary(): void
    {
        $checkedAt = now()->subMinute();

        Website::query()->create([
            'name' => 'Site Normal',
            'url' => 'https://normal.ardatamedia.co.id',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'live_status' => 'online',
            'last_checked_at' => $checkedAt->copy()->subMinutes(2),
        ]);

        Website::query()->create([
            'name' => 'Site Down',
            'url' => 'https://down.ardatamedia.co.id',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'live_status' => 'down',
            'last_checked_at' => $checkedAt,
        ]);

        VpsServer::query()->create([
            'name' => 'VPS-01',
            'ip_address' => '103.10.10.10',
            'agent_endpoint_url' => 'https://103.10.10.10/status.php',
            'threshold_percent' => 85,
            'check_interval_minutes' => 5,
            'is_active' => true,
            'status' => 'aman',
            'last_checked_at' => $checkedAt->copy()->subMinutes(1),
        ]);

        $response = $this->getJson(route('monitoring.status'));

        $response->assertOk()
            ->assertJsonPath('total_websites', 2)
            ->assertJsonPath('online_websites', 1)
            ->assertJsonPath('problem_websites', 1)
            ->assertJsonPath('total_vps', 1)
            ->assertJsonPath('warning_vps', 0)
            ->assertJsonPath('has_problem', true);

        $this->assertStringContainsString('1/2 Website Online', (string) $response->json('status_summary'));
        $this->assertStringContainsString('1 Bermasalah', (string) $response->json('status_summary'));
    }
}
