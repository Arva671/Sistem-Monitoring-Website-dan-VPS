<?php

namespace Tests\Unit;

use App\Models\SeoProperty;
use App\Services\GoogleSearchConsoleService;
use App\Services\SeoTechnicalAuditService;
use App\Services\SerperSearchService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoTechnicalAuditTest extends TestCase
{
    public function test_parses_html_meta_robots_and_googlebot_directives(): void
    {
        $service = new SeoTechnicalAuditService;

        $noindexHtml = '<html><head><meta content="index, nofollow" name="robots"><meta name="Googlebot" content="NOINDEX, follow"></head></html>';
        $res = $service->parseHtmlMetaRobots($noindexHtml);
        $this->assertTrue($res['has_noindex']);
        $this->assertTrue($res['has_nofollow']);
        $this->assertSame('googlebot', $res['tag_name']);

        $noneHtml = '<html><head><meta name="robots" content="none"></head></html>';
        $noneRes = $service->parseHtmlMetaRobots($noneHtml);
        $this->assertTrue($noneRes['has_noindex']);
        $this->assertTrue($noneRes['has_nofollow']);

        $okHtml = '<html><head><meta name="robots" content="index, follow"></head></html>';
        $okRes = $service->parseHtmlMetaRobots($okHtml);
        $this->assertFalse($okRes['has_noindex']);
        $this->assertFalse($okRes['has_nofollow']);
    }

    public function test_parses_x_robots_tag_http_headers_case_insensitively(): void
    {
        $service = new SeoTechnicalAuditService;

        $blocked = $service->parseHeaderRobots([
            'X-Robots-Tag' => ['all', 'googlebot: noindex, noarchive'],
        ]);
        $this->assertTrue($blocked['has_noindex']);
        $this->assertFalse($blocked['has_nofollow']);

        $otherBotOnly = $service->parseHeaderRobots([
            'x-robots-tag' => ['bingbot: noindex'],
        ]);
        $this->assertFalse($otherBotOnly['has_noindex']);

        $globalNone = $service->parseHeaderRobots([
            'X-Robots-Tag' => ['none'],
        ]);
        $this->assertTrue($globalNone['has_noindex']);
        $this->assertTrue($globalNone['has_nofollow']);
    }

    public function test_evaluates_robots_txt_precedence_and_wildcards(): void
    {
        $service = new SeoTechnicalAuditService;

        $robots = <<<'TXT'
User-agent: *
Disallow: /admin/
Allow: /admin/public-page
Disallow: /*.pdf$

User-agent: Googlebot
Disallow: /private/
Allow: /private/open
TXT;

        // Googlebot group overrides * group per RFC 9309
        $this->assertTrue($service->evaluateRobotsTxt($robots, '/admin/panel')['allowed']);
        $this->assertFalse($service->evaluateRobotsTxt($robots, '/private/secret')['allowed']);
        $this->assertTrue($service->evaluateRobotsTxt($robots, '/private/open')['allowed']);

        $wildcardRobots = <<<'TXT'
User-agent: *
Disallow: /staging/
Disallow: /files/*.pdf$
Allow: /staging/demo
TXT;
        $this->assertFalse($service->evaluateRobotsTxt($wildcardRobots, '/staging/app')['allowed']);
        $this->assertTrue($service->evaluateRobotsTxt($wildcardRobots, '/staging/demo')['allowed']);
        $this->assertFalse($service->evaluateRobotsTxt($wildcardRobots, '/files/report.pdf')['allowed']);
        $this->assertTrue($service->evaluateRobotsTxt($wildcardRobots, '/files/report.html')['allowed']);
    }

    public function test_detects_canonical_from_html_and_http_link_header(): void
    {
        $service = new SeoTechnicalAuditService;

        $htmlWithRelativeCanonical = '<html><head><link href="/blog/seo-teknis" rel="canonical"></head></html>';
        $canonical = $service->extractCanonicalUrl($htmlWithRelativeCanonical, [], 'https://ardata.example.com/blog/seo-teknis');
        $this->assertSame('https://ardata.example.com/blog/seo-teknis', $canonical);

        $headerCanonical = $service->extractCanonicalUrl(
            '<html><head><title>Doc</title></head></html>',
            ['Link' => ['<https://ardata.example.com/utama>; rel="canonical"']],
            'https://ardata.example.com/duplikat'
        );
        $this->assertSame('https://ardata.example.com/utama', $headerCanonical);
        $this->assertNotSame(
            $service->normalizeForComparison('https://ardata.example.com/duplikat'),
            $service->normalizeForComparison((string) $headerCanonical)
        );
    }

    public function test_parses_nested_sitemap_index_and_urlset(): void
    {
        $sitemapIndex = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <sitemap><loc>https://ardata.example.com/sitemap-pages.xml</loc></sitemap>
    <sitemap><loc>https://ardata.example.com/sitemap-posts.xml</loc></sitemap>
</sitemapindex>
XML;

        $pagesXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc>https://ardata.example.com/</loc></url>
    <url><loc>https://ardata.example.com/layanan</loc></url>
</urlset>
XML;

        $postsXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc>https://ardata.example.com/blog/panduan-seo</loc></url>
</urlset>
XML;

        Http::fake([
            'https://ardata.example.com/sitemap.xml' => Http::response($sitemapIndex, 200, ['Content-Type' => 'application/xml']),
            'https://ardata.example.com/sitemap-pages.xml' => Http::response($pagesXml, 200, ['Content-Type' => 'application/xml']),
            'https://ardata.example.com/sitemap-posts.xml' => Http::response($postsXml, 200, ['Content-Type' => 'application/xml']),
        ]);

        $service = new SeoTechnicalAuditService;
        $urls = $service->fetchSitemapUrls('https://ardata.example.com/sitemap.xml');

        $this->assertCount(3, $urls);
        $this->assertContains('https://ardata.example.com/', $urls);
        $this->assertContains('https://ardata.example.com/layanan', $urls);
        $this->assertContains('https://ardata.example.com/blog/panduan-seo', $urls);
    }

    public function test_audit_url_evaluates_redirects_canonical_and_metadata(): void
    {
        Cache::flush();

        Http::fake([
            'https://site.example.com/promo' => Http::response('', 301, ['Location' => '/penawaran-baru']),
            'https://site.example.com/penawaran-baru' => Http::response(
                '<html><head><title>Penawaran</title><meta name="description" content="Promo aktif"><link rel="canonical" href="https://site.example.com/penawaran-baru"></head><body>Konten</body></html>',
                200
            ),
            'https://site.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
        ]);

        $service = new SeoTechnicalAuditService;
        $audit = $service->auditUrl('https://site.example.com/promo');

        $this->assertSame(200, $audit['http_status']);
        $this->assertTrue($audit['is_redirected']);
        $this->assertSame(1, $audit['redirect_hops']);
        $this->assertSame('https://site.example.com/penawaran-baru', $audit['final_url']);
        $this->assertFalse($audit['canonical_matches']);
        $this->assertFalse($audit['is_indexable']);
        $this->assertSame('Penawaran', $audit['title']);
        $this->assertTrue($audit['has_meta_description']);
    }

    public function test_serper_search_service_normalizes_urls_without_subpage_false_positives(): void
    {
        $service = new SerperSearchService;

        $this->assertTrue($service->urlsMatchForSerp(
            'https://ardata.example.com/jasa-seo',
            'http://www.ardata.example.com/jasa-seo/'
        ));
        $this->assertFalse($service->urlsMatchForSerp(
            'https://ardata.example.com/jasa-seo',
            'https://ardata.example.com/jasa-seo/paket-bisnis'
        ));

        config()->set('services.serper.key', 'serper-test-key');
        config()->set('services.serpapi.key', '');

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'organic' => [
                    ['position' => 1, 'title' => 'Subpage Lain', 'link' => 'https://ardata.example.com/jasa-seo/lain'],
                    ['position' => 2, 'title' => 'Target Tepat', 'link' => 'https://www.ardata.example.com/jasa-seo/'],
                ],
            ], 200),
        ]);

        $result = $service->checkSiteIndex('https://ardata.example.com/jasa-seo');
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['found']);
        $this->assertTrue($result['is_indicative']);
        $this->assertSame('serper', $result['provider']);
        $this->assertSame(2, $result['position']);
    }

    public function test_gsc_service_signs_jwt_parses_response_and_handles_403_429(): void
    {
        Cache::flush();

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
            'client_email' => 'seo-bot@ardata-test.iam.gserviceaccount.com',
            'private_key' => $privateKeyPem,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR);

        $gscService = new GoogleSearchConsoleService;
        $credentials = $gscService->parseServiceAccountJson($saJson);
        $jwt = $gscService->buildSignedJwtAssertion($credentials, 1700000000);
        $this->assertCount(3, explode('.', $jwt));

        // Build unpersisted SeoProperty model stub for pure unit inspection with Mockery/subclassed update no-op
        $property = new class extends SeoProperty
        {
            public function update(array $attributes = [], array $options = []): bool
            {
                foreach ($attributes as $k => $v) {
                    $this->setAttribute($k, $v);
                }

                return true;
            }
        };
        $property->forceFill([
            'gsc_site_url' => 'sc-domain:ardata.example.com',
            'gsc_service_account_json' => $saJson,
            'daily_gsc_quota_used' => 0,
            'quota_reset_date' => now()->timezone('UTC')->toDateString(),
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test-token'], 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' => Http::sequence()
                ->push([
                    'inspectionResult' => [
                        'indexStatusResult' => [
                            'verdict' => 'PASS',
                            'coverageState' => 'Submitted and indexed',
                            'robotsTxtState' => 'ALLOWED',
                            'indexingState' => 'INDEXING_ALLOWED',
                            'pageFetchState' => 'SUCCESSFUL',
                            'googleCanonical' => 'https://ardata.example.com/',
                            'userCanonical' => 'https://ardata.example.com/',
                            'lastCrawlTime' => '2026-12-08T10:15:30Z',
                        ],
                    ],
                ], 200)
                ->push(['error' => ['code' => 403, 'message' => 'User does not have sufficient permission']], 403)
                ->push(['error' => ['code' => 429, 'message' => 'Quota exceeded']], 429),
        ]);

        $ok = $gscService->inspectUrl($property, 'https://ardata.example.com/');
        $this->assertTrue($ok['ok']);
        $this->assertSame('PASS', $ok['verdict']);
        $this->assertSame('Submitted and indexed', $ok['coverage_state']);
        $this->assertSame('ALLOWED', $ok['robots_txt_state']);
        $this->assertSame(1, $property->daily_gsc_quota_used);

        $forbidden = $gscService->inspectUrl($property, 'https://ardata.example.com/');
        $this->assertFalse($forbidden['ok']);
        $this->assertSame(403, $forbidden['http_status']);
        $this->assertStringContainsString('seo-bot@ardata-test.iam.gserviceaccount.com', (string) $forbidden['error']);
        $this->assertStringContainsString('Owner', (string) $forbidden['error']);

        $rateLimited = $gscService->inspectUrl($property, 'https://ardata.example.com/');
        $this->assertFalse($rateLimited['ok']);
        $this->assertSame(429, $rateLimited['http_status']);
        $this->assertStringContainsString('429', (string) $rateLimited['error']);
    }
}
