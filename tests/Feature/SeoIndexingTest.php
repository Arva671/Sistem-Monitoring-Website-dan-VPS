<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Models\WhatsappSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoIndexingTest extends TestCase
{
    use RefreshDatabase;

    private function makeValidServiceAccountJson(): string
    {
        $pkeyConfig = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $opensslCandidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
        ]);
        foreach ($opensslCandidates as $candidate) {
            if (is_file($candidate)) {
                $pkeyConfig['config'] = $candidate;
                break;
            }
        }
        $res = openssl_pkey_new($pkeyConfig);
        $this->assertNotFalse($res);
        openssl_pkey_export($res, $privateKeyPem, null, $pkeyConfig);

        return (string) json_encode([
            'type' => 'service_account',
            'project_id' => 'ardata-monitor-test',
            'private_key_id' => 'key-123',
            'private_key' => $privateKeyPem,
            'client_email' => 'seo-bot@ardata-monitor-test.iam.gserviceaccount.com',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]);
    }

    public function test_separate_seo_route_redirects_to_websites_live_and_indexing(): void
    {
        $this->get('/seo-indexing')
            ->assertRedirect(route('websites.index', ['category' => 'live_and_indexing']));

        $this->get('/websites?category=live_and_indexing')
            ->assertOk()
            ->assertDontSee('href="'.route('seo.index').'"', false);
    }

    public function test_websites_live_and_indexing_gsc_upload_test_sitemap_deindex_and_export(): void
    {
        Cache::flush();

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '6281234567890',
            'is_active' => true,
            'alert_cooldown_minutes' => 60,
        ]);

        $saJson = $this->makeValidServiceAccountJson();
        $uploadedFile = UploadedFile::fake()->createWithContent('gsc-sa.json', $saJson);

        // 1. Create website with live_and_indexing + GSC Service Account JSON upload
        $this->post(route('websites.store'), [
            'name' => 'Portal SEO Ardata',
            'url' => 'https://seo-client.example.com',
            'tech_stack' => 'Laravel',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'gsc_site_url' => 'sc-domain:seo-client.example.com',
            'sitemap_url' => 'https://seo-client.example.com/sitemap.xml',
            'preferred_method' => 'gsc_api',
            'gsc_service_account_file' => $uploadedFile,
        ])->assertRedirect(route('websites.index'));

        $website = Website::query()->where('name', 'Portal SEO Ardata')->firstOrFail();
        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $this->assertTrue($property->hasGscCredentials());
        $this->assertSame('sc-domain:seo-client.example.com', $property->gsc_site_url);

        // Ensure private_key is NEVER leaked in /websites HTML
        $this->get(route('websites.index'))
            ->assertOk()
            ->assertDontSee('BEGIN PRIVATE KEY')
            ->assertSee('Portal SEO Ardata');

        // 2. Test GSC connection + Sync Sitemap
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.mock-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://searchconsole.googleapis.com/webmasters/v3/sites/*' => Http::response([
                'siteUrl' => 'sc-domain:seo-client.example.com',
                'permissionLevel' => 'siteOwner',
            ], 200),
            'https://seo-client.example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<url><loc>https://seo-client.example.com/</loc></url>'
                .'<url><loc>https://seo-client.example.com/layanan</loc></url>'
                .'</urlset>',
                200
            ),
            'https://seo-client.example.com/' => Http::response(
                '<html><head><title>Portal SEO</title><meta name="description" content="Desc"><link rel="canonical" href="https://seo-client.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://seo-client.example.com' => Http::response(
                '<html><head><title>Portal SEO</title><meta name="description" content="Desc"><link rel="canonical" href="https://seo-client.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://seo-client.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' => Http::response([
                'inspectionResult' => [
                    'indexStatusResult' => [
                        'verdict' => 'PASS',
                        'coverageState' => 'Submitted and indexed',
                        'robotsTxtState' => 'ALLOWED',
                        'indexingState' => 'INDEXING_ALLOWED',
                        'pageFetchState' => 'SUCCESSFUL',
                        'googleCanonical' => 'https://seo-client.example.com/',
                        'userCanonical' => 'https://seo-client.example.com/',
                        'lastCrawlTime' => '2026-12-09T01:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        $this->post(route('websites.test-gsc', $website))->assertRedirect();
        $this->post(route('websites.sync-sitemap', $website))->assertRedirect();
        $this->assertGreaterThanOrEqual(2, SeoUrl::query()->where('seo_property_id', $property->id)->count());

        // 3. Check website -> PASS / indexed via GSC URL Inspection API
        $this->post(route('websites.check', $website))->assertRedirect();
        $website->refresh();
        $this->assertSame('indexed', $website->google_index_status);
        $this->assertSame('valid', $website->canonical_status);
        $this->assertSame('success', $website->login_status);

        // 4. Transition indexed -> deindexed triggers critical WhatsApp Fonnte alert
        Http::swap(new Factory);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.mock-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://seo-client.example.com/' => Http::response(
                '<html><head><title>Portal SEO</title><link rel="canonical" href="https://seo-client.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://seo-client.example.com' => Http::response(
                '<html><head><title>Portal SEO</title><link rel="canonical" href="https://seo-client.example.com/"></head><body>OK</body></html>',
                200
            ),
            'https://seo-client.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' => Http::response([
                'inspectionResult' => [
                    'indexStatusResult' => [
                        'verdict' => 'NEUTRAL',
                        'coverageState' => 'Crawled - currently not indexed',
                        'robotsTxtState' => 'ALLOWED',
                        'indexingState' => 'INDEXING_ALLOWED',
                        'pageFetchState' => 'SUCCESSFUL',
                    ],
                ],
            ], 200),
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'sent'], 200),
        ]);

        $this->post(route('websites.check', $website))->assertRedirect();
        $website->refresh();
        $this->assertSame('deindexed', $website->google_index_status);
        $this->assertSame('failed', $website->login_status);
        $this->assertGreaterThanOrEqual(1, AlertHistory::query()->where('is_success', true)->count());

        // 5. Export SEO CSV
        $this->get(route('websites.seo-export', ['website_id' => $website->id]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_blocked_technical_detected_for_noindex_without_burning_gsc_quota(): void
    {
        $website = Website::query()->create([
            'name' => 'Blocked Site',
            'url' => 'https://blocked.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        SeoProperty::query()->create([
            'website_id' => $website->id,
            'name' => 'Blocked Site',
            'base_url' => 'https://blocked.example.com',
            'preferred_method' => 'auto',
            'is_active' => true,
        ]);

        Http::fake([
            'https://blocked.example.com' => Http::response(
                '<html><head><meta name="robots" content="noindex, nofollow"></head><body>Private</body></html>',
                200
            ),
            'https://blocked.example.com/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200),
        ]);

        $this->post(route('websites.check', $website))->assertRedirect();
        $website->refresh();
        $this->assertSame('blocked_technical', $website->google_index_status);
        $this->assertFalse($website->robots_txt_allowed);
        $this->assertSame('failed', $website->login_status);
    }

    public function test_gsc_trends_cwv_and_commands_execute_with_official_api_fakes(): void
    {
        config()->set('services.pagespeed.key', 'test-psi-key');

        $saJson = $this->makeValidServiceAccountJson();
        $website = Website::query()->create([
            'name' => 'GSC CWV Target',
            'url' => 'https://cwv-target.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        SeoProperty::query()->create([
            'website_id' => $website->id,
            'name' => 'GSC CWV Target',
            'base_url' => 'https://cwv-target.example.com',
            'gsc_site_url' => 'sc-domain:cwv-target.example.com',
            'gsc_service_account_json' => $saJson,
            'preferred_method' => 'gsc_api',
            'monitor_cwv' => true,
            'is_active' => true,
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.mock'], 200),
            'https://searchconsole.googleapis.com/webmasters/v3/sites/*/searchAnalytics/query' => Http::response([
                'rows' => [
                    ['keys' => ['2026-12-08'], 'clicks' => 42, 'impressions' => 500, 'ctr' => 0.084, 'position' => 6.2],
                ],
            ], 200),
            'https://www.googleapis.com/pagespeedonline/v5/runPagespeed*' => Http::response([
                'loadingExperience' => [
                    'overall_category' => 'FAST',
                    'metrics' => [
                        'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 1900],
                        'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 110],
                        'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 5],
                    ],
                ],
                'lighthouseResult' => [
                    'categories' => ['performance' => ['score' => 0.93]],
                    'audits' => [],
                ],
            ], 200),
        ]);

        $this->post(route('websites.sync-gsc-trends', $website))->assertRedirect();
        $this->post(route('websites.check-cwv', $website))->assertRedirect();

        $this->assertDatabaseHas('seo_gsc_daily_metrics', [
            'clicks' => 42,
            'impressions' => 500,
        ]);
        $this->assertDatabaseHas('seo_cwv_checks', [
            'strategy' => 'mobile',
            'performance_score' => 93,
            'overall_status' => 'good',
        ]);
        $this->assertDatabaseHas('seo_cwv_checks', [
            'strategy' => 'desktop',
            'performance_score' => 93,
            'overall_status' => 'good',
        ]);

        $this->artisan('seo:sync-gsc-cwv', ['--website' => $website->id, '--force' => true])
            ->assertExitCode(0);
    }
}
