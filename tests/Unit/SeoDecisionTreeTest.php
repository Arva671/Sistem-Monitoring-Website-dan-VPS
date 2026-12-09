<?php

namespace Tests\Unit;

use App\Models\SeoIndexCheck;
use App\Models\SeoUrl;
use App\Services\FonnteService;
use App\Services\GoogleSearchConsoleService;
use App\Services\IncidentService;
use App\Services\SeoIndexingService;
use App\Services\SeoTechnicalAuditService;
use App\Services\SerperSearchService;
use Mockery;
use Tests\TestCase;

class SeoDecisionTreeTest extends TestCase
{
    protected function makeService(?FonnteService $fonnteService = null): SeoIndexingService
    {
        return new SeoIndexingService(
            new SeoTechnicalAuditService,
            new GoogleSearchConsoleService,
            new SerperSearchService,
            $fonnteService ?? new FonnteService,
            new IncidentService($fonnteService ?? new FonnteService)
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function baseCleanAudit(): array
    {
        return [
            'http_status' => 200,
            'final_url' => 'https://ardata.example.com/jasa',
            'is_redirected' => false,
            'redirect_hops' => 0,
            'robots_allowed' => true,
            'robots_rule_detail' => null,
            'has_noindex' => false,
            'has_nofollow' => false,
            'noindex_source' => null,
            'canonical_url' => 'https://ardata.example.com/jasa',
            'canonical_matches' => true,
            'in_sitemap' => true,
            'title' => 'Jasa IT',
            'has_meta_description' => true,
            'is_indexable' => true,
            'blocking_reasons' => [],
            'error_message' => null,
        ];
    }

    public function test_classifies_technical_noindex_or_http_error_as_blocked_technical(): void
    {
        $service = $this->makeService();
        $url = (new SeoUrl)->forceFill([
            'id' => 1,
            'url' => 'https://ardata.example.com/jasa',
            'index_status' => 'indexed',
            'in_sitemap' => true,
        ]);

        $audit = $this->baseCleanAudit();
        $audit['has_noindex'] = true;
        $audit['noindex_source'] = 'Meta Tag <meta name="robots">';
        $audit['is_indexable'] = false;
        $audit['blocking_reasons'] = ['Terdeteksi directive noindex (Meta Tag <meta name="robots">).'];

        $decision = $service->evaluateIndexDiagnosis($url, $audit, null, null, 'technical_only');

        $this->assertSame('blocked_technical', $decision['index_status']);
        $this->assertFalse($decision['is_indexable']);
        $this->assertStringContainsString('noindex', $decision['diagnosis_summary']);
        $this->assertStringContainsString('Hapus directive noindex', $decision['recommended_action']);
    }

    public function test_classifies_indexed_to_deindexed_transition_via_gsc(): void
    {
        $service = $this->makeService();
        $url = (new SeoUrl)->forceFill([
            'id' => 2,
            'url' => 'https://ardata.example.com/jasa',
            'index_status' => 'indexed',
            'in_sitemap' => true,
        ]);

        $gscFail = [
            'ok' => true,
            'http_status' => 200,
            'verdict' => 'FAIL',
            'coverage_state' => 'Crawled - currently not indexed',
            'robots_txt_state' => 'ALLOWED',
            'indexing_state' => 'INDEXING_ALLOWED',
            'page_fetch_state' => 'SUCCESSFUL',
            'google_canonical' => 'https://ardata.example.com/jasa',
            'user_canonical' => 'https://ardata.example.com/jasa',
            'last_crawl_time' => now(),
            'error' => null,
        ];

        $decision = $service->evaluateIndexDiagnosis($url, $this->baseCleanAudit(), $gscFail, null, 'gsc_api');

        $this->assertSame('deindexed', $decision['index_status']);
        $this->assertTrue($decision['is_indexable']);
        $this->assertStringContainsString('DE-INDEX', $decision['diagnosis_summary']);
    }

    public function test_preserves_indexed_status_on_transient_gsc_429_rate_limit(): void
    {
        $service = $this->makeService();
        $url = (new SeoUrl)->forceFill([
            'id' => 3,
            'url' => 'https://ardata.example.com/jasa',
            'index_status' => 'indexed',
            'last_verdict' => 'PASS',
            'in_sitemap' => true,
        ]);

        $gscRateLimit = [
            'ok' => false,
            'http_status' => 429,
            'error' => 'Rate limit GSC API',
        ];

        $decision = $service->evaluateIndexDiagnosis($url, $this->baseCleanAudit(), $gscRateLimit, null, 'gsc_api');

        $this->assertSame('indexed', $decision['index_status']);
        $this->assertStringContainsString('gagal', $decision['diagnosis_summary']);
        $this->assertStringContainsString('2.000/hari', $decision['recommended_action']);
    }

    public function test_marks_serp_result_explicitly_as_indicative(): void
    {
        $service = $this->makeService();
        $url = (new SeoUrl)->forceFill([
            'id' => 4,
            'url' => 'https://ardata.example.com/jasa',
            'index_status' => 'pending',
            'in_sitemap' => false,
        ]);

        $serpMissing = [
            'ok' => true,
            'provider' => 'serper',
            'found' => false,
            'is_indicative' => true,
            'query' => 'site:https://ardata.example.com/jasa',
            'position' => null,
            'error' => null,
        ];

        $decision = $service->evaluateIndexDiagnosis($url, $this->baseCleanAudit(), null, $serpMissing, 'serper');

        $this->assertSame('not_indexed_yet', $decision['index_status']);
        $this->assertStringContainsString('Indikatif SERP', $decision['coverage_state']);
        $this->assertStringContainsString('bukan verifikasi resmi GSC', $decision['diagnosis_summary']);
    }

    public function test_fonnte_alert_fires_only_on_critical_transitions(): void
    {
        $fonnteMock = Mockery::mock(FonnteService::class);
        $fonnteMock->shouldReceive('sendSeoAlert')
            ->once()
            ->withArgs(function (string $targetName, int $seoUrlId, string $heading): bool {
                return $seoUrlId === 99 && str_contains($heading, 'DE-INDEX');
            })
            ->andReturn(['sent' => true, 'reason' => 'OK']);

        $service = $this->makeService($fonnteMock);
        $url = (new SeoUrl)->forceFill(['id' => 99, 'url' => 'https://ardata.example.com/important']);

        // Case 1: indexed -> deindexed => MUST notify Fonnte
        $deindexedCheck = (new SeoIndexCheck)->forceFill([
            'method_used' => 'gsc_api',
            'index_status' => 'deindexed',
            'http_status' => 200,
            'diagnosis_summary' => 'Hilang dari indeks',
            'recommended_action' => 'Cek GSC',
        ]);
        $res1 = $service->dispatchCriticalAlertIfNeeded($url, $deindexedCheck, 'indexed', $this->baseCleanAudit());
        $this->assertTrue($res1['sent']);

        // Case 2: pending -> not_indexed_yet => MUST NOT notify Fonnte (anti-spam)
        $notIndexedCheck = (new SeoIndexCheck)->forceFill([
            'method_used' => 'gsc_api',
            'index_status' => 'not_indexed_yet',
            'http_status' => 200,
            'diagnosis_summary' => 'Belum terindeks',
            'recommended_action' => 'Request indexing',
        ]);
        $res2 = $service->dispatchCriticalAlertIfNeeded($url, $notIndexedCheck, 'pending', $this->baseCleanAudit());
        $this->assertFalse($res2['sent']);

        // Case 3: deindexed -> deindexed (repeat run) => MUST NOT notify Fonnte again
        $res3 = $service->dispatchCriticalAlertIfNeeded($url, $deindexedCheck, 'deindexed', $this->baseCleanAudit());
        $this->assertFalse($res3['sent']);
    }
}
