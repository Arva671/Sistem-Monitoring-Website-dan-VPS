<?php

namespace Tests\Feature;

use App\Models\SeoProperty;
use App\Models\SeoSetting;
use App\Models\Website;
use App\Services\IncidentService;
use App\Services\SeoUrlDiscoveryService;
use App\Services\WebsiteMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GscAndLiveRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_check_retries_once_and_recovers_if_second_attempt_succeeds(): void
    {
        Http::fake([
            'https://example-retry.test/*' => Http::sequence()
                ->push('Gateway Timeout', 504)
                ->push('<html><body><h1>Welcome Back</h1></body></html>', 200),
            'https://example-retry.test' => Http::sequence()
                ->push('Gateway Timeout', 504)
                ->push('<html><body><h1>Welcome Back</h1></body></html>', 200),
        ]);

        $website = Website::query()->create([
            'name' => 'Retry Test',
            'url' => 'https://example-retry.test',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
        ]);

        $service = new WebsiteMonitorService(app(IncidentService::class), 0);
        $checked = $service->checkWebsite($website);

        $this->assertSame('online', $checked->live_status);
        $this->assertSame(200, $checked->http_status);
        $this->assertDatabaseCount('error_logs', 0);
    }

    public function test_live_check_marks_down_only_after_second_attempt_fails(): void
    {
        Http::fake([
            'https://example-down.test*' => Http::sequence()
                ->push('Server Error', 503)
                ->push('Server Error', 503),
        ]);

        $website = Website::query()->create([
            'name' => 'Down Test',
            'url' => 'https://example-down.test',
            'check_category' => 'live_only',
            'check_interval_minutes' => 5,
            'is_active' => true,
        ]);

        $service = new WebsiteMonitorService(app(IncidentService::class), 0);
        $checked = $service->checkWebsite($website);

        $this->assertSame('down', $checked->live_status);
        $this->assertSame(503, $checked->http_status);
        $this->assertDatabaseHas('error_logs', [
            'target_type' => 'website',
            'target_id' => $website->id,
            'category' => 'website_down',
        ]);
    }

    public function test_global_gsc_setting_acts_as_default_and_can_be_updated(): void
    {
        $json = json_encode([
            'type' => 'service_account',
            'client_email' => 'ardata-gsc@example.iam.gserviceaccount.com',
            'private_key' => "-----BEGIN PRIVATE KEY-----\nTEST\n-----END PRIVATE KEY-----\n",
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR);

        $response = $this->put(route('gsc-settings.update'), [
            'gsc_service_account_json' => $json,
        ]);

        $response->assertRedirect();
        $this->assertTrue(SeoSetting::current()->hasGscServiceAccount());
        $this->assertSame('ardata-gsc@example.iam.gserviceaccount.com', SeoSetting::current()->clientEmail());

        $website = Website::query()->create([
            'name' => 'Ardata Web',
            'url' => 'https://ardata.test',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
        ]);

        $property = SeoProperty::query()->create([
            'website_id' => $website->id,
            'name' => 'Ardata Web',
            'base_url' => 'https://ardata.test',
            'gsc_site_url' => 'https://ardata.test/',
        ]);

        $this->assertTrue($property->hasGscCredentials());
        $this->assertSame($json, $property->resolvedGscServiceAccountJson());
    }

    public function test_multi_sitemap_discovery_persists_multiple_sitemaps_and_detects_new_urls_on_reload(): void
    {
        $robots = "User-agent: *\nSitemap: https://multi-sitemap.test/post-sitemap.xml\nSitemap: https://multi-sitemap.test/page-sitemap.xml\n";
        $postSitemapInitial = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://multi-sitemap.test/artikel-1</loc></url></urlset>';
        $postSitemapReload = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://multi-sitemap.test/artikel-1</loc></url><url><loc>https://multi-sitemap.test/artikel-2</loc></url></urlset>';
        $pageSitemap = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://multi-sitemap.test/tentang-kami</loc></url></urlset>';

        Http::fake([
            'https://multi-sitemap.test/robots.txt' => Http::response($robots, 200),
            'https://multi-sitemap.test/post-sitemap.xml' => Http::sequence()
                ->push($postSitemapInitial, 200)
                ->push($postSitemapReload, 200),
            'https://multi-sitemap.test/page-sitemap.xml' => Http::response($pageSitemap, 200),
        ]);

        $website = Website::query()->create([
            'name' => 'Multi Sitemap',
            'url' => 'https://multi-sitemap.test',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
        ]);

        $discovery = app(SeoUrlDiscoveryService::class);
        $first = $discovery->discoverForWebsite($website);

        $this->assertTrue($first['ok']);
        $this->assertCount(2, $first['sitemap_urls']);
        $this->assertDatabaseHas('seo_urls', ['url' => 'https://multi-sitemap.test/artikel-1']);
        $this->assertDatabaseHas('seo_urls', ['url' => 'https://multi-sitemap.test/tentang-kami']);

        $reload = $discovery->discoverForWebsite($website);
        $this->assertTrue($reload['ok']);
        $this->assertSame(1, $reload['imported']);
        $this->assertDatabaseHas('seo_urls', ['url' => 'https://multi-sitemap.test/artikel-2']);
    }
}
