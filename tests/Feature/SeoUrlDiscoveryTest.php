<?php

namespace Tests\Feature;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoUrlDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_layer_1_smart_sitemap_discovers_only_posts_and_pages_and_skips_excluded_subsitemaps(): void
    {
        $website = Website::query()->create([
            'name' => 'Smart Blog',
            'url' => 'https://smart-blog.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        Http::fake([
            'https://smart-blog.example.com/robots.txt' => Http::response(
                "User-agent: *\nAllow: /\nSitemap: https://smart-blog.example.com/custom-sitemap-index.xml\n",
                200
            ),
            'https://smart-blog.example.com/custom-sitemap-index.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<sitemap><loc>https://smart-blog.example.com/page-sitemap.xml</loc></sitemap>'
                .'<sitemap><loc>https://smart-blog.example.com/attachment-sitemap.xml</loc></sitemap>'
                .'<sitemap><loc>https://smart-blog.example.com/author-sitemap.xml</loc></sitemap>'
                .'<sitemap><loc>https://smart-blog.example.com/tag-sitemap.xml</loc></sitemap>'
                .'<sitemap><loc>https://smart-blog.example.com/post-sitemap.xml</loc></sitemap>'
                .'</sitemapindex>',
                200
            ),
            'https://smart-blog.example.com/post-sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<url><loc>https://smart-blog.example.com/artikel/panduan-seo</loc><lastmod>2026-12-09</lastmod></url>'
                .'<url><loc>https://smart-blog.example.com/wp-content/uploads/foto.jpg</loc></url>'
                .'<url><loc>https://smart-blog.example.com/author/admin/</loc></url>'
                .'<url><loc>https://smart-blog.example.com/tag/laravel/</loc></url>'
                .'<url><loc>https://smart-blog.example.com/wp-admin/install.php</loc></url>'
                .'<url><loc>https://smart-blog.example.com/dokumen/katalog.pdf</loc></url>'
                .'<url><loc>https://external-site.example.org/promo</loc></url>'
                .'</urlset>',
                200
            ),
        ]);

        $response = $this->postJson(route('websites.discover-urls', $website));
        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('layer', 'sitemap');

        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $storedUrls = SeoUrl::query()->where('seo_property_id', $property->id)->pluck('url')->all();

        $this->assertContains('https://smart-blog.example.com/', $storedUrls);
        $this->assertContains('https://smart-blog.example.com/artikel/panduan-seo', $storedUrls);
        $this->assertCount(2, $storedUrls);

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'page-sitemap.xml')
            || str_contains($req->url(), 'attachment-sitemap.xml')
            || str_contains($req->url(), 'author-sitemap.xml')
            || str_contains($req->url(), 'tag-sitemap.xml'));
    }

    public function test_direct_sitemap_url_with_relative_loc_and_boundary_safe_subsitemap_filter(): void
    {
        $website = Website::query()->create([
            'name' => 'Airline Demo',
            'url' => 'https://www.airline.example.com/en-ae/sitemap.xml',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        Http::fake([
            'https://www.airline.example.com/robots.txt' => Http::response('Not found', 404),
            'https://www.airline.example.com/en-ae/sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<script src="chrome-extension://abc/frames.js"/>'
                .'<sitemap><loc>/en-ae/heritage-sitemap.xml</loc></sitemap>'
                .'<sitemap><loc>https://www.airline.example.com/en-ae/tag-sitemap.xml</loc></sitemap>'
                .'</sitemapindex>',
                200
            ),
            'https://www.airline.example.com/en-ae/heritage-sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<url><loc>/content/airline/en-ae.html</loc></url>'
                .'<url><loc>https://www.airline.example.com/en-ae/destinations/krabi</loc></url>'
                .'<url><loc>https://www.airline.example.com/en-ae/baggage</loc></url>'
                .'</urlset>',
                200
            ),
        ]);

        $this->postJson(route('websites.discover-urls', $website))
            ->assertOk()
            ->assertJsonPath('layer', 'sitemap');

        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $storedUrls = SeoUrl::query()->where('seo_property_id', $property->id)->pluck('url')->all();

        $this->assertSame('https://www.airline.example.com/en-ae/sitemap.xml', $property->sitemap_url);
        $this->assertContains('https://www.airline.example.com/en-ae/', $storedUrls);
        $this->assertContains('https://www.airline.example.com/content/airline/en-ae.html', $storedUrls);
        $this->assertContains('https://www.airline.example.com/en-ae/destinations/krabi', $storedUrls);
        $this->assertContains('https://www.airline.example.com/en-ae/baggage', $storedUrls);
        foreach ($storedUrls as $stored) {
            $this->assertStringNotContainsString('.xml', $stored);
        }

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'tag-sitemap.xml'));
    }

    public function test_layer_2_wordpress_rest_api_fallback_when_no_sitemap_exists(): void
    {
        $website = Website::query()->create([
            'name' => 'WP Tanpa Sitemap',
            'url' => 'https://wp-nositemap.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        Http::fake([
            'https://wp-nositemap.example.com/robots.txt' => Http::response('Not found', 404),
            'https://wp-nositemap.example.com/sitemap_index.xml' => Http::response('Not found', 404),
            'https://wp-nositemap.example.com/wp-sitemap.xml' => Http::response('Not found', 404),
            'https://wp-nositemap.example.com/sitemap.xml' => Http::response('Not found', 404),
            'https://wp-nositemap.example.com/wp-json/wp/v2/posts*' => Http::response([
                ['link' => 'https://wp-nositemap.example.com/berita-terbaru'],
                ['link' => 'https://wp-nositemap.example.com/wp-content/uploads/banner.png'],
            ], 200),
            'https://wp-nositemap.example.com/wp-json/wp/v2/pages*' => Http::response([
                ['link' => 'https://wp-nositemap.example.com/tentang-kami#tim'],
            ], 200),
        ]);

        $response = $this->postJson(route('websites.discover-urls', $website));
        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('layer', 'wp_api');

        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $storedUrls = SeoUrl::query()->where('seo_property_id', $property->id)->pluck('url')->all();

        $this->assertContains('https://wp-nositemap.example.com/', $storedUrls);
        $this->assertContains('https://wp-nositemap.example.com/berita-terbaru', $storedUrls);
        $this->assertNotContains('https://wp-nositemap.example.com/tentang-kami', $storedUrls);
        $this->assertCount(2, $storedUrls);

        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/wp-json/wp/v2/pages'));
        Http::assertNotSent(fn ($req) => $req->url() === 'https://wp-nositemap.example.com/berita-terbaru');
    }

    public function test_layer_3_lightweight_crawler_fallback_when_no_sitemap_and_no_wp_api(): void
    {
        $website = Website::query()->create([
            'name' => 'Custom Static Web',
            'url' => 'https://custom-static.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        Http::fake([
            'https://custom-static.example.com/robots.txt' => Http::response('Not found', 404),
            'https://custom-static.example.com/sitemap_index.xml' => Http::response('Not found', 404),
            'https://custom-static.example.com/wp-sitemap.xml' => Http::response('Not found', 404),
            'https://custom-static.example.com/sitemap.xml' => Http::response('Not found', 404),
            'https://custom-static.example.com/wp-json/*' => Http::response(['message' => 'rest_no_route'], 404),
            'https://custom-static.example.com/' => Http::response(
                '<html><body>'
                .'<a href="/layanan">Layanan</a>'
                .'<a href="/kontak#form">Kontak</a>'
                .'<a href="/brosur.pdf">PDF</a>'
                .'<a href="/feed/">RSS</a>'
                .'<a href="/wp-admin/index.php">Admin</a>'
                .'<a href="https://external.example.org/out">Out</a>'
                .'</body></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
            'https://custom-static.example.com/layanan' => Http::response('<html><body>OK</body></html>', 200, ['Content-Type' => 'text/html']),
            'https://custom-static.example.com/kontak' => Http::response('<html><body>OK</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $response = $this->postJson(route('websites.discover-urls', $website));
        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('layer', 'crawler');

        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $storedUrls = SeoUrl::query()->where('seo_property_id', $property->id)->pluck('url')->all();

        $this->assertContains('https://custom-static.example.com/', $storedUrls);
        $this->assertContains('https://custom-static.example.com/layanan', $storedUrls);
        $this->assertContains('https://custom-static.example.com/kontak', $storedUrls);
        $this->assertCount(3, $storedUrls);
    }

    public function test_lazy_load_seo_urls_popup_endpoints_filter_search_and_single_url_check(): void
    {
        $website = Website::query()->create([
            'name' => 'Ardata Portal',
            'url' => 'https://portal.example.com',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        $property = SeoProperty::query()->create([
            'website_id' => $website->id,
            'name' => 'Ardata Portal',
            'base_url' => 'https://portal.example.com',
            'preferred_method' => 'auto',
            'is_active' => true,
        ]);

        SeoUrl::query()->create([
            'seo_property_id' => $property->id,
            'url' => 'https://portal.example.com/',
            'url_hash' => SeoUrl::makeUrlHash('https://portal.example.com/'),
            'source' => 'sitemap',
            'index_status' => 'indexed',
            'http_status' => 200,
            'is_indexable' => true,
        ]);

        SeoUrl::query()->create([
            'seo_property_id' => $property->id,
            'url' => 'https://portal.example.com/area-rahasia',
            'url_hash' => SeoUrl::makeUrlHash('https://portal.example.com/area-rahasia'),
            'source' => 'crawler',
            'index_status' => 'blocked_technical',
            'http_status' => 403,
            'is_indexable' => false,
            'blocking_reason' => 'HTTP 403 Forbidden',
        ]);

        $pendingUrl = SeoUrl::query()->create([
            'seo_property_id' => $property->id,
            'url' => 'https://portal.example.com/layanan',
            'url_hash' => SeoUrl::makeUrlHash('https://portal.example.com/layanan'),
            'source' => 'wp_api',
            'index_status' => 'pending',
            'is_indexable' => true,
        ]);

        $this->get(route('websites.index', ['category' => 'live_and_indexing']))
            ->assertOk()
            ->assertSee('3 URL ditemukan • Lihat daftar');

        $listRes = $this->getJson(route('websites.seo-urls.index', [
            'website' => $website->id,
            'status' => 'blocked_technical',
            'search' => 'rahasia',
        ]));

        $listRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.indexed', 1)
            ->assertJsonPath('summary.blocked_technical', 1)
            ->assertJsonCount(1, 'urls')
            ->assertJsonPath('urls.0.path', '/area-rahasia')
            ->assertJsonPath('urls.0.status_label', 'Web Pribadi (HTTP 403)');

        Http::fake([
            'https://portal.example.com/layanan' => Http::response(
                '<html><head><title>Layanan Kami</title><meta name="description" content="Layanan IT"><link rel="canonical" href="https://portal.example.com/layanan"></head><body>OK</body></html>',
                200
            ),
            'https://portal.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
        ]);

        $checkRes = $this->postJson(route('websites.seo-urls.check', [$website, $pendingUrl]));
        $checkRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('item.id', $pendingUrl->id)
            ->assertJsonPath('item.path', '/layanan')
            ->assertJsonPath('item.index_status', 'indexable')
            ->assertJsonPath('item.status_label', 'Indexable (Teknis OK)')
            ->assertJsonPath('summary.indexable', 1);

        $this->assertStringContainsString(
            'Hubungkan GSC untuk status live Google',
            (string) $checkRes->json('item.detail_hint')
        );
    }

    public function test_waf_403_returns_failure_without_stamping_last_synced_at_and_manual_xml_import_works(): void
    {
        $website = Website::query()->create([
            'name' => 'Cloudflare Protected Site',
            'url' => 'https://cf-blocked.example.com/',
            'check_category' => 'live_and_indexing',
            'check_interval_minutes' => 60,
            'is_active' => true,
        ]);

        Http::fake([
            'https://cf-blocked.example.com/*' => Http::response('Forbidden', 403),
        ]);

        $discoverRes = $this->postJson(route('websites.discover-urls', $website));
        $discoverRes->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('blocked_by_waf', true);

        $property = SeoProperty::query()->where('website_id', $website->id)->firstOrFail();
        $this->assertNull($property->last_synced_at);

        $xmlPayload = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc>https://cf-blocked.example.com/artikel-satu/</loc><lastmod>2026-12-14T00:00:00+00:00</lastmod></url>
    <url><loc>https://cf-blocked.example.com/artikel-dua/</loc></url>
    <url><loc>https://cf-blocked.example.com/wp-content/uploads/foto.jpg</loc></url>
    <url><loc>https://other-domain.example.com/luar/</loc></url>
</urlset>
XML;

        $importRes = $this->postJson(route('websites.seo-urls.store', $website), [
            'urls_text' => $xmlPayload,
        ]);

        $importRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('total_urls', 3);

        $this->assertDatabaseHas('seo_urls', ['url' => 'https://cf-blocked.example.com/artikel-satu/']);
        $this->assertDatabaseHas('seo_urls', ['url' => 'https://cf-blocked.example.com/artikel-dua/']);
        $this->assertDatabaseMissing('seo_urls', ['url' => 'https://other-domain.example.com/luar']);
    }
}
