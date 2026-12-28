<?php

namespace Tests\Feature;

use App\Models\SeoProperty;
use App\Models\Website;
use App\Models\WhatsappSetting;
use App\Services\FonnteService;
use App\Services\InternalArticleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }
}
