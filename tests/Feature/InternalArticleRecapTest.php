<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\SeoProperty;
use App\Models\Website;
use App\Models\WhatsappSetting;
use App\Services\FonnteService;
use App\Services\InternalArticleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InternalArticleRecapTest extends TestCase
{
    use RefreshDatabase;

    public function test_fetches_internal_articles_and_syncs_finished_urls_to_matching_seo_property(): void
    {
        Http::fake([
            InternalArticleService::API_URL => Http::response([
                'success' => true,
                'data' => [
                    [
                        'id' => 501,
                        'articleDate' => '2026-12-28',
                        'picName' => 'Arva',
                        'topic' => 'Laravel vs Next.js untuk Dashboard Monitoring',
                        'postAt' => 'ardata.co.id',
                        'resultStatus' => 'SELESAI',
                        'resultUrl' => 'https://ardata.co.id/laravel-vs-nextjs/',
                    ],
                    [
                        'id' => 502,
                        'articleDate' => '2026-12-28',
                        'picName' => 'Nena',
                        'topic' => 'Artikel Masih Pending',
                        'postAt' => 'ardata.co.id',
                        'resultStatus' => 'PENDING',
                        'resultUrl' => null,
                    ],
                ],
            ], 200),
        ]);

        $website = Website::query()->create([
            'name' => 'Ardata',
            'url' => 'https://ardata.co.id',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
        ]);

        SeoProperty::query()->create([
            'website_id' => $website->id,
            'name' => 'Ardata',
            'base_url' => 'https://ardata.co.id',
        ]);

        $service = app(InternalArticleService::class);
        $result = $service->fetchArticles('2026-12-28');

        $this->assertTrue($result['ok']);
        $this->assertCount(2, $result['articles']);

        $added = $service->syncFinishedUrlsToSeoProperties($result['articles']);
        $this->assertSame(1, $added);
        $this->assertDatabaseHas('seo_urls', [
            'url' => 'https://ardata.co.id/laravel-vs-nextjs/',
        ]);
    }

    public function test_daily_article_recap_sends_to_whatsapp_group_via_fonnte(): void
    {
        Http::fake([
            InternalArticleService::API_URL => Http::response([
                'success' => true,
                'data' => [
                    [
                        'id' => 501,
                        'articleDate' => '2026-12-28',
                        'picName' => 'Arva',
                        'topic' => 'Artikel Baru Ardata',
                        'postAt' => 'ardata.co.id',
                        'resultStatus' => 'SELESAI',
                        'resultUrl' => 'https://ardata.co.id/artikel-baru/',
                    ],
                ],
            ], 200),
            'https://api.fonnte.com/send' => Http::response([
                'status' => true,
                'detail' => 'success',
            ], 200),
        ]);

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '1203630482910482@g.us',
            'is_active' => true,
            'trigger_website_down' => true,
            'trigger_redirect' => true,
            'trigger_login_failed' => true,
            'trigger_vps_full' => true,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => true,
        ]);

        $res = app(FonnteService::class)->sendDailyArticlesRecap('2026-12-28');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['sent']);
        $this->assertSame(1, $res['count']);

        $history = AlertHistory::query()->latest('id')->firstOrFail();
        $this->assertStringContainsString("1. *Artikel Baru Ardata*\nhttps://ardata.co.id/artikel-baru/", $history->message);
        $this->assertStringNotContainsString('(Arva)', $history->message);
    }

    public function test_scheduled_article_recap_catches_up_after_midnight_delay_and_prevents_duplicates(): void
    {
        Http::fake([
            InternalArticleService::API_URL => Http::response([
                'success' => true,
                'data' => [
                    [
                        'id' => 510,
                        'articleDate' => '2026-12-28',
                        'picName' => 'Arva',
                        'topic' => 'WordPress Elementor vs Vibe Coding Antigravity',
                        'postAt' => 'ardata.co.id',
                        'resultStatus' => 'SELESAI',
                        'resultUrl' => 'https://ardata.co.id/wordpress-elementor-vs-vibe-coding-antigravity/',
                    ],
                ],
            ], 200),
            'https://api.fonnte.com/send' => Http::response([
                'status' => true,
                'detail' => 'success',
            ], 200),
        ]);

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '120363427488828465@g.us',
            'is_active' => true,
            'trigger_website_down' => false,
            'trigger_redirect' => false,
            'trigger_login_failed' => false,
            'trigger_vps_full' => false,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => false,
        ]);

        // An early morning manual test at 09:24 WIB on 2026-12-28 must NOT block the 21:00 WIB scheduled recap
        AlertHistory::query()->create([
            'target_type' => 'system',
            'target_name' => 'Rekap Artikel Terbaru 2026-12-28',
            'alert_type' => 'recap',
            'channel' => 'fonnte',
            'recipient' => '120363427488828465@g.us',
            'message' => 'Morning test',
            'is_success' => true,
            'http_status' => 200,
            'sent_at' => Carbon::parse('2026-12-28 09:24:00', 'Asia/Jakarta')->utc(),
        ]);

        // Cron delayed by GitHub Actions until 06:40 WIB the next morning (2026-12-29)
        $delayedRunTime = Carbon::parse('2026-12-29 06:40:00', 'Asia/Jakarta');
        Carbon::setTestNow($delayedRunTime);

        try {
            $firstRun = app(FonnteService::class)->sendScheduledArticlesRecap(
                allowTodayBefore21: false,
                referenceTime: $delayedRunTime
            );

            $this->assertTrue($firstRun['ok']);
            $this->assertTrue($firstRun['sent']);
            $this->assertSame(1, $firstRun['count']);
            $this->assertStringContainsString('2026-12-28', $firstRun['message']);

            // Subsequent cron tick 15 minutes later must NOT send duplicate recap
            $secondTime = Carbon::parse('2026-12-29 06:55:00', 'Asia/Jakarta');
            Carbon::setTestNow($secondTime);

            $secondRun = app(FonnteService::class)->sendScheduledArticlesRecap(
                allowTodayBefore21: false,
                referenceTime: $secondTime
            );

            $this->assertTrue($secondRun['ok']);
            $this->assertFalse($secondRun['sent']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_website_and_vps_error_notifications_are_disabled_by_default(): void
    {
        Config::set('services.cron.secret', 'secret-cron-123');

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '120363427488828465@g.us',
            'is_active' => true,
            'trigger_website_down' => false,
            'trigger_redirect' => false,
            'trigger_login_failed' => false,
            'trigger_vps_full' => false,
            'notify_on_recovery' => false,
        ]);

        Http::fake();

        $seoAlert = app(FonnteService::class)->sendSeoAlert(
            'https://client.example.com/post/',
            1,
            'Halaman Terblokir Teknis'
        );
        $this->assertFalse($seoAlert['sent']);

        $this->withHeaders(['Authorization' => 'Bearer secret-cron-123'])
            ->getJson(route('cron.recap'))
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertNothingSent();
    }
}
