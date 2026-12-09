<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\User;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductionReadinessAndAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_displays_seo_summary_and_seo_drawer_ai_analyze_endpoint(): void
    {
        Config::set('services.ai.enabled', true);
        Config::set('services.ai.provider', 'deepseek');
        Config::set('services.ai.api_key', 'test-deepseek-key');
        Config::set('services.ai.model', 'deepseek-chat');
        Config::set('services.ai.base_url', 'https://api.deepseek.com/v1');

        Website::query()->create([
            'name' => 'Web Terindeks',
            'url' => 'https://indexed.ardatamedia.co.id',
            'check_category' => 'live_only',
            'robots_txt_allowed' => true,
            'meta_robots' => 'index, follow',
            'canonical_status' => 'valid',
            'google_index_status' => 'indexed',
            'seo_checked_at' => now(),
        ]);

        $blockedWeb = Website::query()->create([
            'name' => 'Web Noindex',
            'url' => 'https://blocked.ardatamedia.co.id',
            'check_category' => 'live_only',
            'robots_txt_allowed' => false,
            'meta_robots' => 'noindex, nofollow',
            'canonical_status' => 'mismatch',
            'google_index_status' => 'deindexed',
            'seo_checked_at' => now(),
            'seo_issues' => ['Tag meta robots mengandung noindex.'],
        ]);

        $seoErrorLog = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => $blockedWeb->id,
            'target_name' => 'blocked.ardatamedia.co.id',
            'category' => 'seo_deindexed',
            'http_code' => 'DE-INDEX',
            'initial_url' => $blockedWeb->url,
            'technical_log' => 'Target: https://blocked.ardatamedia.co.id\nStatus: DE-INDEXED',
            'status' => 'unresolved',
            'occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Ringkasan SEO &amp; Live Indexing', false)
            ->assertSee('2 / 2')
            ->assertSee('De-Index Google');

        Http::fake([
            'https://api.deepseek.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => "Penyebab Kemungkinan:\nTag noindex dan robots.txt memblokir Googlebot.\n\nLangkah Perbaikan Cepat:\n1. Hapus meta robots noindex dan izinkan / di robots.txt.",
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->postJson(route('seo.analyze', $blockedWeb))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertStringContainsString('robots.txt', (string) $seoErrorLog->fresh()->ai_summary);
    }

    public function test_cron_endpoints_require_valid_secret_and_execute_commands(): void
    {
        Config::set('services.cron.secret', 'super-secret-cron-token');

        $this->getJson(route('cron.monitor'))->assertStatus(401);
        $this->getJson(route('cron.monitor', ['secret' => 'wrong']))->assertStatus(401);

        $this->withHeaders(['Authorization' => 'Bearer super-secret-cron-token'])
            ->getJson(route('cron.monitor'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task', 'monitor:run');

        $this->withHeaders(['Authorization' => 'Bearer super-secret-cron-token'])
            ->getJson(route('cron.seo'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task', 'seo:check-indexing');

        $this->withHeaders(['Authorization' => 'Bearer super-secret-cron-token'])
            ->getJson(route('cron.recap'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task', 'monitor:whatsapp-recap');

        $this->withHeaders(['Authorization' => 'Bearer super-secret-cron-token'])
            ->getJson(route('cron.prune'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('task', 'monitor:prune-logs');
    }

    public function test_login_logout_and_user_management_roles_and_password_updates(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin-test@ardatamedia.com',
            'role' => 'admin',
            'password' => Hash::make('secret123'),
        ]);

        $this->get(route('login'))->assertOk();

        $this->post(route('login.attempt'), [
            'email' => 'admin-test@ardatamedia.com',
            'password' => 'secret123',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($admin);

        // Admin creates a viewer account
        $this->post(route('users.store'), [
            'name' => 'Viewer Baru',
            'email' => 'viewer-baru@ardatamedia.com',
            'role' => 'viewer',
            'password' => 'viewer123',
            'password_confirmation' => 'viewer123',
        ])->assertRedirect(route('users.index'));

        $viewer = User::query()->where('email', 'viewer-baru@ardatamedia.com')->firstOrFail();
        $this->assertTrue($viewer->isViewer());

        // Logout admin, login as viewer
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($viewer);

        // Viewer cannot create or delete users
        $this->post(route('users.store'), [
            'name' => 'Unauthorized',
            'email' => 'nope@ardatamedia.com',
            'role' => 'admin',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertForbidden();

        // Viewer cannot change another user's password
        $this->patch(route('users.password', $admin), [
            'password' => 'hacked123',
            'password_confirmation' => 'hacked123',
        ])->assertForbidden();

        // Viewer CAN change their own password
        $this->patch(route('users.password', $viewer), [
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('newpass123', $viewer->fresh()->password));
    }
}
