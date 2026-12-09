<?php

namespace Tests\Feature;

use App\Models\AlertHistory;
use App\Models\SeoIndexCheck;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\User;
use App\Models\WhatsappSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoIndexingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_end_to_end_sitemap_sync_bulk_csv_gsc_deindex_fonnte_and_export(): void
    {
        Cache::flush();

        $admin = User::factory()->create(['role' => 'admin']);

        WhatsappSetting::query()->create([
            'fonnte_token' => 'test-fonnte-token',
            'target_recipient' => '6281234567890',
            'is_active' => true,
            'alert_cooldown_minutes' => 60,
        ]);

        // Generate valid RSA Service Account JSON for real JWT signing test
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

        $keyResource = openssl_pkey_new($pkeyConfig);
        $this->assertNotFalse($keyResource);
        openssl_pkey_export($keyResource, $privateKeyPem, null, $pkeyConfig);

        $saJson = json_encode([
            'type' => 'service_account',
            'client_email' => 'seo@ardata.iam.gserviceaccount.com',
            'private_key' => $privateKeyPem,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR);

        $saFile = UploadedFile::fake()->createWithContent('gsc-sa.json', $saJson);

        // 1. Create SEO Property with uploaded Service Account JSON (stored encrypted)
        $this->actingAs($admin)
            ->post(route('seo.properties.store'), [
                'name' => 'Ardata Main',
                'base_url' => 'https://ardata.example.com',
                'gsc_site_url' => 'sc-domain:ardata.example.com',
                'sitemap_url' => 'https://ardata.example.com/sitemap.xml',
                'preferred_method' => 'auto',
                'check_interval_minutes' => 1440,
                'gsc_service_account_file' => $saFile,
            ])
            ->assertRedirect();

        $property = SeoProperty::query()->firstOrFail();
        $rawEncrypted = $property->getRawOriginal('gsc_service_account_json');
        $this->assertNotEmpty($rawEncrypted);
        $this->assertNotSame($saJson, $rawEncrypted);
        $this->assertSame($saJson, Crypt::decryptString($rawEncrypted));

        // 2. Sync nested sitemap.xml
        Http::fake([
            'https://ardata.example.com/sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://ardata.example.com/sitemap-main.xml</loc></sitemap></sitemapindex>',
                200
            ),
            'https://ardata.example.com/sitemap-main.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://ardata.example.com/layanan-web</loc></url></urlset>',
                200
            ),
        ]);

        $this->actingAs($admin)
            ->post(route('seo.properties.sync-sitemap', $property))
            ->assertRedirect();

        $this->assertDatabaseHas('seo_urls', [
            'seo_property_id' => $property->id,
            'url' => 'https://ardata.example.com/layanan-web',
            'source' => 'sitemap',
            'in_sitemap' => true,
        ]);

        // 3. Bulk CSV import with duplicate filtering
        $csvFile = UploadedFile::fake()->createWithContent(
            'urls.csv',
            "url\nhttps://ardata.example.com/layanan-web\nhttps://ardata.example.com/blokir-noindex\n"
        );

        $this->actingAs($admin)
            ->post(route('seo.urls.store'), [
                'seo_property_id' => $property->id,
                'urls_file' => $csvFile,
            ])
            ->assertRedirect();

        $this->assertSame(2, SeoUrl::query()->where('seo_property_id', $property->id)->count());

        $serviceUrl = SeoUrl::query()->where('url', 'https://ardata.example.com/layanan-web')->firstOrFail();
        $noindexUrl = SeoUrl::query()->where('url', 'https://ardata.example.com/blokir-noindex')->firstOrFail();

        // 4. First check: /layanan-web is 200 OK & GSC PASS -> indexed; /blokir-noindex has <meta noindex> -> blocked_technical
        Http::swap(new Factory);
        Cache::flush();

        Http::fake([
            'https://ardata.example.com/layanan-web' => Http::response(
                '<html><head><title>Layanan Web</title><meta name="description" content="Jasa web"><link rel="canonical" href="https://ardata.example.com/layanan-web"></head><body>OK</body></html>',
                200
            ),
            'https://ardata.example.com/blokir-noindex' => Http::response(
                '<html><head><meta name="robots" content="noindex, nofollow"></head><body>Blocked</body></html>',
                200
            ),
            'https://ardata.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.token'], 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' => Http::sequence()
                ->push([
                    'inspectionResult' => [
                        'indexStatusResult' => [
                            'verdict' => 'PASS',
                            'coverageState' => 'Submitted and indexed',
                            'robotsTxtState' => 'ALLOWED',
                            'indexingState' => 'INDEXING_ALLOWED',
                            'pageFetchState' => 'SUCCESSFUL',
                            'googleCanonical' => 'https://ardata.example.com/layanan-web',
                            'userCanonical' => 'https://ardata.example.com/layanan-web',
                            'lastCrawlTime' => '2026-12-08T12:00:00Z',
                        ],
                    ],
                ], 200)
                ->push([
                    'inspectionResult' => [
                        'indexStatusResult' => [
                            'verdict' => 'FAIL',
                            'coverageState' => 'Crawled - currently not indexed',
                            'robotsTxtState' => 'ALLOWED',
                            'indexingState' => 'INDEXING_ALLOWED',
                            'pageFetchState' => 'SUCCESSFUL',
                            'googleCanonical' => 'https://ardata.example.com/layanan-web',
                            'userCanonical' => 'https://ardata.example.com/layanan-web',
                        ],
                    ],
                ], 200),
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'sent'], 200),
        ]);

        $this->actingAs($admin)->post(route('seo.urls.check', $serviceUrl))->assertRedirect();
        $this->assertSame('indexed', $serviceUrl->fresh()->index_status);

        $this->actingAs($admin)->post(route('seo.urls.check', $noindexUrl))->assertRedirect();
        $this->assertSame('blocked_technical', $noindexUrl->fresh()->index_status);

        // 5. Second check on /layanan-web via Artisan command: drops to deindexed + triggers Fonnte WA alert
        $this->artisan('seo:check-indexing', ['--property' => $property->id, '--force' => true, '--limit' => 1])
            ->assertExitCode(0);

        $this->assertSame('deindexed', $serviceUrl->fresh()->index_status);
        $this->assertTrue(
            AlertHistory::query()
                ->where('target_type', 'seo')
                ->where('target_id', $serviceUrl->id)
                ->where('is_success', true)
                ->exists()
        );
        $this->assertGreaterThanOrEqual(2, SeoIndexCheck::query()->count());

        // 6. Search UI filter & CSV export
        $this->actingAs($admin)
            ->get(route('seo.index', ['search' => 'LAYANAN-WEB']))
            ->assertOk()
            ->assertSee('ardata.example.com/layanan-web');

        $exportResponse = $this->actingAs($admin)->get(route('seo.export', ['status' => 'deindexed']));
        $exportResponse->assertOk();
        $this->assertStringContainsString('https://ardata.example.com/layanan-web', $exportResponse->streamedContent());
    }
}
