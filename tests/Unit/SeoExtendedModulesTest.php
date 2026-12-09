<?php

namespace Tests\Unit;

use App\Models\SeoCwvCheck;
use App\Models\SeoIndexCheck;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Services\CoreWebVitalsService;
use App\Services\FonnteService;
use App\Services\RobotsAndAiCrawlerService;
use App\Services\SeoAlertService;
use App\Services\SeoTechnicalAuditService;
use App\Services\SitemapWatcherService;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SeoExtendedModulesTest extends TestCase
{
    public function test_robots_and_ai_crawler_matrix_evaluates_ai_bots_llms_txt_and_regressions(): void
    {
        $service = new RobotsAndAiCrawlerService;

        $robots = <<<'TXT'
User-agent: GPTBot
Disallow: /

User-agent: OAI-SearchBot
Allow: /

User-agent: ClaudeBot
Disallow: /private/

User-agent: Googlebot
Allow: /

User-agent: *
Disallow: /admin/
TXT;

        $matrix = $service->evaluateBotsMatrix($robots, '/layanan-seo');

        $this->assertSame('allowed', $matrix['*']['status']);
        $this->assertSame('allowed', $matrix['Googlebot']['status']);
        $this->assertSame('allowed', $matrix['Bingbot']['status']);
        $this->assertSame('blocked', $matrix['GPTBot']['status']);
        $this->assertSame('allowed', $matrix['OAI-SearchBot']['status']);
        $this->assertSame('allowed', $matrix['ClaudeBot']['status']);
        $this->assertSame('unspecified', $matrix['PerplexityBot']['status']);
        $this->assertSame('unspecified', $matrix['Google-Extended']['status']);
        $this->assertSame('unspecified', $matrix['Bytespider']['status']);

        $prev = ['bots' => $matrix];
        $newMatrix = $matrix;
        $newMatrix['PerplexityBot'] = ['status' => 'blocked', 'detail' => 'Disallow: /', 'group' => 'ai'];
        $newlyBlocked = $service->extractNewlyBlockedBots($prev, ['bots' => $newMatrix]);

        $this->assertSame(['PerplexityBot'], $newlyBlocked);

        Http::fake([
            'https://ardata.example.com/robots.txt' => Http::response($robots, 200),
            'https://ardata.example.com/llms.txt' => Http::response("# Ardata Media\nPanduan AI untuk situs resmi.", 200),
        ]);

        $domainAudit = $service->auditDomainAccess('https://ardata.example.com/');
        $this->assertTrue($domainAudit['has_llms_txt']);
        $this->assertSame(200, $domainAudit['llms_txt_status']);
        $this->assertStringContainsString('Ardata Media', (string) $domainAudit['llms_txt_excerpt']);
        $this->assertNotNull($domainAudit['robots_hash']);
    }

    public function test_sitemap_watcher_parses_gzipped_xml_with_lastmod_and_priority(): void
    {
        $rawXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url>
        <loc>https://ardata.example.com/</loc>
        <lastmod>2026-12-08T10:00:00Z</lastmod>
        <priority>1.0</priority>
    </url>
    <url>
        <loc>https://ardata.example.com/blog/ai-crawler</loc>
        <lastmod>2026-12-09</lastmod>
        <priority>0.8</priority>
    </url>
</urlset>
XML;

        $gzipped = gzencode($rawXml);
        $this->assertNotFalse($gzipped);

        Http::fake([
            'https://ardata.example.com/sitemap.xml.gz' => Http::response($gzipped, 200, ['Content-Type' => 'application/x-gzip']),
        ]);

        $watcher = new SitemapWatcherService(new SeoTechnicalAuditService);
        $result = $watcher->fetchSitemapEntries('https://ardata.example.com/sitemap.xml.gz');

        $this->assertTrue($result['ok']);
        $this->assertCount(2, $result['entries']);
        $this->assertSame('2026-12-08T10:00:00Z', $result['entries'][0]['lastmod']);
        $this->assertSame('1.0', $result['entries'][0]['priority']);
        $this->assertSame('2026-12-09', $result['entries'][1]['lastmod']);
        $this->assertSame('0.8', $result['entries'][1]['priority']);
    }

    public function test_technical_audit_records_redirect_chain_http_canonical_and_metadata_lengths(): void
    {
        Http::fake([
            'https://promo.example.com/old' => Http::response('', 301, ['Location' => 'https://promo.example.com/new']),
            'https://promo.example.com/new' => Http::response(
                '<html><head><title>Judul Halaman SEO</title><meta name="description" content="Deskripsi SEO lengkap untuk pengujian panjang karakter"><meta name="robots" content="index, follow, noarchive, nosnippet"><link rel="canonical" href="https://promo.example.com/new"></head><body>OK</body></html>',
                200,
                ['X-Robots-Tag' => 'index', 'Link' => '<https://promo.example.com/other>; rel="canonical"']
            ),
            'https://promo.example.com/robots.txt' => Http::response("User-agent: *\nAllow: /", 200),
        ]);

        $audit = (new SeoTechnicalAuditService)->auditUrl('https://promo.example.com/old');

        $this->assertSame(200, $audit['http_status']);
        $this->assertCount(2, $audit['redirect_chain']);
        $this->assertSame(301, $audit['redirect_chain'][0]['status']);
        $this->assertTrue($audit['has_noarchive']);
        $this->assertTrue($audit['has_nosnippet']);
        $this->assertSame('mismatch', $audit['canonical_status']);
        $this->assertSame('https://promo.example.com/other', $audit['http_canonical_url']);
        $this->assertSame(17, $audit['title_length']);
        $this->assertGreaterThan(20, $audit['description_length']);
    }

    public function test_core_web_vitals_service_parses_crux_and_lab_metrics_and_classifies_thresholds(): void
    {
        $alertMock = Mockery::mock(SeoAlertService::class);
        $cwvService = new CoreWebVitalsService($alertMock);

        $goodPayload = [
            'loadingExperience' => [
                'overall_category' => 'FAST',
                'metrics' => [
                    'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 1850],
                    'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 120],
                    'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 4],
                    'FIRST_CONTENTFUL_PAINT_MS' => ['percentile' => 980],
                    'EXPERIMENTAL_TIME_TO_FIRST_BYTE' => ['percentile' => 310],
                ],
            ],
            'lighthouseResult' => [
                'categories' => ['performance' => ['score' => 0.94]],
                'audits' => [],
            ],
        ];

        $goodParsed = $cwvService->parsePageSpeedPayload($goodPayload);
        $this->assertSame(94, $goodParsed['performance_score']);
        $this->assertSame(1850.0, $goodParsed['lcp_ms']);
        $this->assertSame(120.0, $goodParsed['inp_ms']);
        $this->assertSame(0.04, $goodParsed['cls_score']);
        $this->assertSame('field_and_lab', $goodParsed['data_source']);
        $this->assertSame('good', $goodParsed['overall_status']);

        $poorPayload = [
            'lighthouseResult' => [
                'categories' => ['performance' => ['score' => 0.38]],
                'audits' => [
                    'largest-contentful-paint' => ['numericValue' => 4850],
                    'experimental-interaction-to-next-paint' => ['numericValue' => 560],
                    'cumulative-layout-shift' => ['numericValue' => 0.31],
                    'first-contentful-paint' => ['numericValue' => 3100],
                    'server-response-time' => ['numericValue' => 920],
                ],
            ],
        ];

        $poorParsed = $cwvService->parsePageSpeedPayload($poorPayload);
        $this->assertSame(38, $poorParsed['performance_score']);
        $this->assertSame('lab_only', $poorParsed['data_source']);
        $this->assertSame('poor', $poorParsed['overall_status']);
    }

    public function test_seo_alert_service_triggers_only_on_real_regressions_and_skips_maintenance(): void
    {
        $fonnteMock = Mockery::mock(FonnteService::class);
        $fonnteMock->shouldReceive('sendSeoAlert')->times(3)->andReturn(['sent' => true, 'reason' => 'OK']);

        $alertService = new SeoAlertService($fonnteMock);

        $property = (new SeoProperty)->forceFill(['id' => 5, 'name' => 'Site A', 'base_url' => 'https://site-a.example.com']);
        $activeWebsite = (new Website)->forceFill(['id' => 1, 'is_maintenance' => false]);
        $maintenanceWebsite = (new Website)->forceFill(['id' => 2, 'is_maintenance' => true]);

        $url = (new SeoUrl)->forceFill(['id' => 10, 'url' => 'https://site-a.example.com/page']);
        $mismatchCheck = (new SeoIndexCheck)->forceFill([
            'method_used' => 'technical_only',
            'index_status' => 'blocked_technical',
            'http_status' => 200,
            'canonical_status' => 'mismatch',
            'diagnosis_summary' => 'Canonical menunjuk URL lain.',
            'recommended_action' => 'Perbaiki rel=canonical.',
        ]);

        // 1. Canonical regression valid -> mismatch fires alert
        $resCanon = $alertService->notifyIndexOrTechnicalRegression(
            $url,
            $mismatchCheck,
            'indexed',
            'valid',
            ['has_noindex' => false, 'http_status' => 200, 'robots_allowed' => true, 'canonical_status' => 'mismatch'],
            $activeWebsite
        );
        $this->assertTrue($resCanon['sent']);

        // 2. Newly blocked AI bot in robots.txt fires alert
        $resBot = $alertService->notifyRobotsAndAiCrawlerRegression($property, ['GPTBot'], $activeWebsite);
        $this->assertTrue($resBot['sent']);

        // 3. CWV good -> poor fires alert
        $poorCwv = (new SeoCwvCheck)->forceFill([
            'strategy' => 'mobile',
            'target_url' => 'https://site-a.example.com',
            'performance_score' => 39,
            'lcp_ms' => 4500,
            'inp_ms' => 520,
            'cls_score' => 0.30,
            'overall_status' => 'poor',
        ]);
        $resCwv = $alertService->notifyCwvRegression($property, $poorCwv, 'good', $activeWebsite);
        $this->assertTrue($resCwv['sent']);

        // 4. Maintenance website skips alert even on Good -> Poor
        $resMaint = $alertService->notifyCwvRegression($property, $poorCwv, 'good', $maintenanceWebsite);
        $this->assertFalse($resMaint['sent']);
    }
}
