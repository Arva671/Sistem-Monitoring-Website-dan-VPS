<?php

namespace Tests\Feature;

use App\Jobs\RunMonitoringCheckJob;
use App\Models\User;
use App\Models\VpsServer;
use App\Models\Website;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ArdataImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/vps')->assertRedirect('/login');
        $this->get('/websites')->assertRedirect('/login');
    }

    public function test_viewer_can_read_pages_but_cannot_mutate(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get('/')->assertOk();
        $this->actingAs($viewer)->get('/vps')->assertOk();
        $this->actingAs($viewer)->get('/websites')->assertOk();

        $this->actingAs($viewer)->post('/websites/check-all')->assertForbidden();
    }

    public function test_seeder_registers_vps_dummy_1_and_2_with_formatted_gb_labels(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', 'admin@ardatamedia.com')->firstOrFail();

        $response = $this->actingAs($admin)->get('/vps');
        $response->assertOk();
        $response->assertSee('VPS Dummy 1');
        $response->assertSee('VPS Dummy 2');
        $response->assertSee('35% (5,6 GB / 16 GB)');
        $response->assertSee('28 GB / 100 GB (sisa 72 GB)');
        $response->assertSee('48 GB / 50 GB (sisa 2 GB)');
        $response->assertSee('Auto-Refresh (30d)');
    }

    public function test_admin_can_toggle_maintenance_and_dispatch_bulk_check_jobs(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $vps = VpsServer::query()->create([
            'name' => 'VPS Test',
            'ip_address' => '127.0.0.1',
            'agent_endpoint_url' => 'http://127.0.0.1:9002',
            'threshold_percent' => 80,
            'is_active' => true,
            'is_maintenance' => false,
        ]);

        $website = Website::query()->create([
            'name' => 'Web Test',
            'url' => 'https://example.com',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
            'is_maintenance' => false,
        ]);

        $this->actingAs($admin)
            ->patch(route('vps.maintenance', $vps))
            ->assertRedirect();
        $this->assertTrue($vps->fresh()->is_maintenance);

        $this->actingAs($admin)
            ->patch(route('websites.maintenance', $website))
            ->assertRedirect();
        $this->assertTrue($website->fresh()->is_maintenance);

        $this->actingAs($admin)
            ->post(route('websites.check-all'), ['include_vps' => 1])
            ->assertRedirect();

        Queue::assertPushed(RunMonitoringCheckJob::class, 2);
    }
}
