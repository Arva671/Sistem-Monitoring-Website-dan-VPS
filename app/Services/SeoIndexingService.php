<?php

namespace App\Services;

use App\Models\MonitoringLog;
use App\Models\SeoIndexCheck;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class SeoIndexingService
{
    protected RobotsAndAiCrawlerService $robotsService;

    protected SitemapWatcherService $sitemapWatcher;

    protected CoreWebVitalsService $cwvService;

    protected SeoAlertService $seoAlertService;

    public function __construct(
        protected SeoTechnicalAuditService $technicalAuditService,
        protected GoogleSearchConsoleService $gscService,
        protected SerperSearchService $serperService,
        protected FonnteService $fonnteService,
        protected IncidentService $incidentService,
        ?RobotsAndAiCrawlerService $robotsService = null,
        ?SitemapWatcherService $sitemapWatcher = null,
        ?CoreWebVitalsService $cwvService = null,
        ?SeoAlertService $seoAlertService = null
    ) {
        $this->robotsService = $robotsService ?? new RobotsAndAiCrawlerService;
        $this->sitemapWatcher = $sitemapWatcher ?? new SitemapWatcherService($this->technicalAuditService);
        $this->seoAlertService = $seoAlertService ?? new SeoAlertService($this->fonnteService);
        $this->cwvService = $cwvService ?? new CoreWebVitalsService($this->seoAlertService);
    }

    /**
     * Sync URLs from an SEO property's sitemap.xml (nested sitemapindex, urlset, or .xml.gz).
     *
     * @return array{imported: int, updated: int, removed: int, total_found: int, error: string|null}
     */
    public function syncSitemap(SeoProperty $property): array
    {
        return $this->sitemapWatcher->syncPropertySitemap($property);
    }

    /**
     * Run indexing checks for due properties (or a single property) respecting daily quota limits.
     *
     * @return array{
     *     properties_checked: int,
     *     urls_checked: int,
     *     indexed: int,
     *     not_indexed_yet: int,
     *     blocked: int,
     *     deindexed: int
     * }
     */
    public function checkDue(?int $propertyId = null, bool $force = false, int $limit = 50): array
    {
        $properties = SeoProperty::query()
            ->active()
            ->when($propertyId !== null, fn ($q) => $q->whereKey($propertyId))
            ->orderBy('id')
            ->get();

        $summary = [
            'properties_checked' => 0,
            'urls_checked' => 0,
            'indexed' => 0,
            'not_indexed_yet' => 0,
            'blocked' => 0,
            'deindexed' => 0,
        ];

        $remainingBudget = max(1, $limit);

        foreach ($properties as $property) {
            if ($remainingBudget <= 0) {
                break;
            }

            if (! $force && ! $property->isDueForCheck()) {
                continue;
            }

            $propStats = $this->checkProperty($property, $remainingBudget);
            $summary['properties_checked']++;
            $summary['urls_checked'] += $propStats['checked'];
            $summary['indexed'] += $propStats['indexed'];
            $summary['not_indexed_yet'] += $propStats['not_indexed_yet'];
            $summary['blocked'] += $propStats['blocked'];
            $summary['deindexed'] += $propStats['deindexed'];

            $remainingBudget -= $propStats['checked'];
        }

        return $summary;
    }

    /**
     * Check URLs belonging to one SEO property, prioritizing unchecked and oldest-checked rows.
     *
     * @return array{
     *     checked: int,
     *     indexed: int,
     *     not_indexed_yet: int,
     *     blocked: int,
     *     deindexed: int
     * }
     */
    public function checkProperty(SeoProperty $property, int $limit = 50): array
    {
        $sitemapLookup = null;
        if (! empty($property->sitemap_url)) {
            $sitemapUrls = $this->technicalAuditService->fetchSitemapUrls((string) $property->sitemap_url);
            if ($sitemapUrls !== []) {
                $sitemapLookup = $this->technicalAuditService->buildNormalizedLookup($sitemapUrls);
            }
        }

        $urls = $property->urls()
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('last_checked_at')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $stats = [
            'checked' => 0,
            'indexed' => 0,
            'not_indexed_yet' => 0,
            'blocked' => 0,
            'deindexed' => 0,
        ];

        foreach ($urls as $seoUrl) {
            $check = $this->checkUrl($seoUrl, $sitemapLookup);
            $stats['checked']++;

            match ($check->index_status) {
                'indexed' => $stats['indexed']++,
                'not_indexed_yet' => $stats['not_indexed_yet']++,
                'blocked_technical' => $stats['blocked']++,
                'deindexed' => $stats['deindexed']++,
                default => null,
            };
        }

        return $stats;
    }

    /**
     * Execute full technical pre-audit + official GSC/SERP check + decision tree + critical WA alert.
     *
     * @param  array<string, bool>|null  $sitemapLookup
     */
    public function checkUrl(SeoUrl $seoUrl, ?array $sitemapLookup = null): SeoIndexCheck
    {
        $property = $seoUrl->property()->with('website')->firstOrFail();
        $previousStatus = (string) $seoUrl->index_status;
        $previousCheck = $seoUrl->latestCheck()->first();
        $previousCanonicalStatus = $previousCheck?->canonical_status;

        $audit = $this->technicalAuditService->auditUrl($seoUrl->url, $sitemapLookup);
        $robotsSnapshotResult = $this->robotsService->syncPropertySnapshot($property, $seoUrl->url);
        if ($robotsSnapshotResult['newly_blocked_bots'] !== []) {
            $this->seoAlertService->notifyRobotsAndAiCrawlerRegression(
                $property,
                $robotsSnapshotResult['newly_blocked_bots'],
                $property->website
            );
        }

        $methodUsed = $this->resolveMethodForProperty($property, $audit);

        $gscResult = null;
        $serpResult = null;

        if ($methodUsed === 'gsc_api') {
            $gscResult = $this->gscService->inspectUrl($property, $seoUrl->url);
        } elseif ($methodUsed === 'serper') {
            $serpResult = $this->serperService->checkSiteIndex($seoUrl->url);
        }

        $decision = $this->evaluateIndexDiagnosis($seoUrl, $audit, $gscResult, $serpResult, $methodUsed);

        $firstIndexedAt = $seoUrl->first_indexed_at;
        if ($decision['index_status'] === 'indexed' && $firstIndexedAt === null) {
            $firstIndexedAt = now();
        }

        $resolvedSitemapMembership = $audit['in_sitemap'] !== null
            ? (bool) $audit['in_sitemap']
            : (bool) $seoUrl->in_sitemap;

        $seoUrl->update([
            'index_status' => $decision['index_status'],
            'last_verdict' => $decision['last_verdict'],
            'coverage_state' => $decision['coverage_state'],
            'http_status' => $audit['http_status'],
            'is_indexable' => $decision['is_indexable'],
            'blocking_reason' => $decision['blocking_reason'],
            'canonical_url' => $decision['canonical_url'],
            'http_canonical_url' => $audit['http_canonical_url'] ?? null,
            'header_robots' => $audit['header_robots'] ?? null,
            'meta_title' => $audit['title'] ?? null,
            'title_length' => (int) ($audit['title_length'] ?? 0),
            'meta_description' => $audit['meta_description'] ?? null,
            'description_length' => (int) ($audit['description_length'] ?? 0),
            'redirect_chain' => $audit['redirect_chain'] ?? [],
            'in_sitemap' => $resolvedSitemapMembership,
            'first_indexed_at' => $firstIndexedAt,
            'last_crawl_time' => $decision['last_crawl_time'],
            'last_checked_at' => now(),
        ]);

        $canonicalStatus = $audit['canonical_status'] ?? ($decision['canonical_matches'] ? 'valid' : 'mismatch');

        $check = SeoIndexCheck::query()->create([
            'seo_url_id' => $seoUrl->id,
            'method_used' => $methodUsed,
            'index_status' => $decision['index_status'],
            'http_status' => $audit['http_status'],
            'is_indexable' => $decision['is_indexable'],
            'robots_allowed' => $audit['robots_allowed'],
            'has_noindex' => $audit['has_noindex'],
            'canonical_matches' => $decision['canonical_matches'],
            'canonical_status' => $canonicalStatus,
            'coverage_state' => $decision['coverage_state'],
            'diagnosis_summary' => $decision['diagnosis_summary'],
            'recommended_action' => $decision['recommended_action'],
            'raw_meta' => [
                'audit' => [
                    'final_url' => $audit['final_url'],
                    'is_redirected' => $audit['is_redirected'],
                    'redirect_hops' => $audit['redirect_hops'],
                    'redirect_chain' => $audit['redirect_chain'] ?? [],
                    'noindex_source' => $audit['noindex_source'],
                    'has_nofollow' => $audit['has_nofollow'] ?? false,
                    'has_noarchive' => $audit['has_noarchive'] ?? false,
                    'has_nosnippet' => $audit['has_nosnippet'] ?? false,
                    'header_robots' => $audit['header_robots'] ?? null,
                    'html_canonical_url' => $audit['html_canonical_url'] ?? $audit['canonical_url'],
                    'http_canonical_url' => $audit['http_canonical_url'] ?? null,
                    'canonical_status' => $canonicalStatus,
                    'robots_rule_detail' => $audit['robots_rule_detail'],
                    'title' => $audit['title'],
                    'title_length' => $audit['title_length'] ?? 0,
                    'meta_description' => $audit['meta_description'] ?? null,
                    'description_length' => $audit['description_length'] ?? 0,
                    'has_meta_description' => $audit['has_meta_description'],
                    'blocking_reasons' => $audit['blocking_reasons'],
                ],
                'gsc' => $gscResult ? [
                    'ok' => $gscResult['ok'],
                    'http_status' => $gscResult['http_status'],
                    'verdict' => $gscResult['verdict'],
                    'coverage_state' => $gscResult['coverage_state'],
                    'robots_txt_state' => $gscResult['robots_txt_state'],
                    'indexing_state' => $gscResult['indexing_state'],
                    'page_fetch_state' => $gscResult['page_fetch_state'],
                    'google_canonical' => $gscResult['google_canonical'],
                    'user_canonical' => $gscResult['user_canonical'],
                    'last_crawl_time' => $gscResult['last_crawl_time']?->toIso8601String(),
                    'error' => $gscResult['error'],
                ] : null,
                'serp' => $serpResult,
            ],
            'checked_at' => now(),
        ]);

        $this->seoAlertService->notifyIndexOrTechnicalRegression(
            $seoUrl->fresh(),
            $check,
            $previousStatus,
            $previousCanonicalStatus,
            $audit,
            $property->website
        );

        return $check;
    }

    /**
     * Backward-compatible website-level SEO check hook (called from RunMonitoringCheckJob 'seo' target
     * and Websites integration without ever calling deprecated Google Custom Search JSON API).
     */
    public function checkWebsite(Website $website): Website
    {
        $property = SeoProperty::query()
            ->where('website_id', $website->id)
            ->first();

        if ($property) {
            $normalizedUrl = SeoUrl::normalizeStoredUrl($website->url);
            $mainSeoUrl = SeoUrl::query()->firstOrCreate(
                [
                    'seo_property_id' => $property->id,
                    'url_hash' => SeoUrl::makeUrlHash($normalizedUrl),
                ],
                [
                    'url' => $normalizedUrl,
                    'source' => 'manual',
                    'index_status' => 'pending',
                    'is_indexable' => true,
                    'in_sitemap' => false,
                ]
            );

            $check = $this->checkUrl($mainSeoUrl);
            $freshUrl = $mainSeoUrl->fresh();
            $rawMeta = is_array($check->raw_meta) ? $check->raw_meta : [];
            $auditMeta = is_array($rawMeta['audit'] ?? null) ? $rawMeta['audit'] : [];
            $blockingReasons = is_array($auditMeta['blocking_reasons'] ?? null) ? $auditMeta['blocking_reasons'] : [];

            $canonicalStatus = 'missing';
            if (! empty($freshUrl->canonical_url)) {
                $canonicalStatus = $check->canonical_matches ? 'valid' : 'mismatch';
            }

            $metaRobotsDisplay = $check->has_noindex
                ? (! empty($auditMeta['noindex_source']) ? $auditMeta['noindex_source'].' (noindex)' : 'noindex')
                : 'index, follow';

            $issues = $blockingReasons;
            if (! empty($freshUrl->blocking_reason) && ! in_array($freshUrl->blocking_reason, $issues, true)) {
                $issues[] = $freshUrl->blocking_reason;
            }
            if ($check->index_status === 'deindexed') {
                $issues[] = $check->diagnosis_summary ?: 'URL terdeteksi DE-INDEX dari Google!';
            }

            $isFailed = in_array($check->index_status, ['blocked_technical', 'deindexed'], true)
                || $check->has_noindex
                || ! $check->robots_allowed;

            $updateData = [
                'canonical_url' => $freshUrl->canonical_url,
                'canonical_status' => $canonicalStatus,
                'robots_txt_allowed' => (bool) $check->robots_allowed,
                'meta_robots' => $metaRobotsDisplay,
                'google_index_status' => $check->index_status,
                'google_indexed_at' => $freshUrl->first_indexed_at ?? $website->google_indexed_at,
                'seo_checked_at' => now(),
                'seo_issues' => array_values(array_unique(array_filter($issues))),
            ];

            if ($check->http_status !== null) {
                $updateData['http_status'] = $check->http_status;
            }

            if ($website->check_category === 'live_and_indexing') {
                $updateData['login_status'] = $isFailed ? 'failed' : 'success';
            }

            $website->update($updateData);

            return $website->fresh();
        }

        $targetDisplay = parse_url($website->url, PHP_URL_HOST) ?: $website->name;
        $startNs = hrtime(true);

        $audit = $this->technicalAuditService->auditUrl($website->url);
        $issues = $audit['blocking_reasons'];
        $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        $canonicalStatus = 'missing';
        if ($audit['canonical_url'] !== null) {
            $canonicalStatus = $audit['canonical_matches'] ? 'valid' : 'mismatch';
        }

        $metaRobotsDisplay = $audit['has_noindex']
            ? ($audit['noindex_source'] ? $audit['noindex_source'].' (noindex)' : 'noindex')
            : ($audit['has_nofollow'] ? 'index, nofollow' : 'index, follow');

        // Use linked SEO Property (GSC API) or Serper/SerpApi indicative check when configured
        $googleIndexStatus = $website->google_index_status ?: 'pending';
        $googleIndexedAt = $website->google_indexed_at;
        $wasPreviouslyIndexed = $website->google_index_status === 'indexed';

        $linkedProperty = SeoProperty::query()
            ->active()
            ->where('website_id', $website->id)
            ->first();

        if ($linkedProperty && $linkedProperty->hasGscCredentials() && $audit['is_indexable']) {
            $gscResult = $this->gscService->inspectUrl($linkedProperty, $website->url);
            if ($gscResult['ok']) {
                $isPass = $gscResult['verdict'] === 'PASS' || $gscResult['coverage_state'] === 'Submitted and indexed';
                if ($isPass) {
                    $googleIndexStatus = 'indexed';
                    $googleIndexedAt = $googleIndexedAt ?? now();
                } else {
                    $googleIndexStatus = $wasPreviouslyIndexed ? 'deindexed' : 'not_indexed_yet';
                    if ($googleIndexStatus === 'deindexed') {
                        $issues[] = 'URL terdeteksi DE-INDEX di Google Search Console!';
                    }
                }
            } else {
                $googleIndexStatus = 'error';
            }
        } elseif ($this->serperService->isConfigured() && $audit['is_indexable']) {
            $serpResult = $this->serperService->checkSiteIndex($website->url);
            if ($serpResult['ok']) {
                if ($serpResult['found']) {
                    $googleIndexStatus = 'indexed';
                    $googleIndexedAt = $googleIndexedAt ?? now();
                } else {
                    $googleIndexStatus = $wasPreviouslyIndexed ? 'deindexed' : 'not_indexed_yet';
                    if ($googleIndexStatus === 'deindexed') {
                        $issues[] = 'URL tidak lagi ditemukan pada Indikatif SERP (site:).';
                    }
                }
            } else {
                $googleIndexStatus = 'error';
            }
        } elseif (! $linkedProperty && ! $this->serperService->isConfigured()) {
            $googleIndexStatus = 'unconfigured';
        }

        $updateData = [
            'canonical_url' => $audit['canonical_url'],
            'canonical_status' => $canonicalStatus,
            'robots_txt_allowed' => $audit['robots_allowed'],
            'meta_robots' => $metaRobotsDisplay,
            'google_index_status' => $googleIndexStatus,
            'google_indexed_at' => $googleIndexedAt,
            'seo_checked_at' => now(),
            'seo_issues' => array_values(array_unique($issues)),
        ];

        if ($audit['http_status'] !== null) {
            $updateData['http_status'] = $audit['http_status'];
        }

        if ($website->check_category === 'live_and_indexing') {
            $updateData['login_status'] = ($audit['has_noindex'] || ! $audit['robots_allowed'] || $googleIndexStatus === 'deindexed')
                ? 'failed'
                : 'success';
        }

        $website->update($updateData);

        $isSeoHealthy = $audit['is_indexable'] && $googleIndexStatus !== 'deindexed';
        $seoSummary = $isSeoHealthy
            ? 'SEO & Indexing normal (Canonical: '.$canonicalStatus.', Robots: OK)'
            : implode(' ', array_slice($issues, 0, 2));

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => $targetDisplay,
            'check_category' => 'seo_indexing',
            'status' => $isSeoHealthy ? 'indexed' : ($googleIndexStatus === 'deindexed' ? 'deindexed' : 'indexing_blocked'),
            'is_healthy' => $isSeoHealthy,
            'http_status' => $audit['http_status'],
            'response_time_ms' => $elapsedMs,
            'summary' => $seoSummary,
            'details' => [
                'url' => $website->url,
                'canonical_url' => $audit['canonical_url'],
                'canonical_status' => $canonicalStatus,
                'robots_txt_allowed' => $audit['robots_allowed'],
                'meta_robots' => $metaRobotsDisplay,
                'google_index_status' => $googleIndexStatus,
                'engine' => 'Technical SEO Audit + GSC/SERP',
            ],
            'checked_at' => now(),
        ]);

        if ($googleIndexStatus === 'deindexed') {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                'category' => 'seo_deindexed',
                'http_code' => 'DE-INDEX',
                'response_time_ms' => $elapsedMs,
                'initial_url' => $website->url,
                'technical_log' => implode("\n", array_merge(
                    ['Target: '.$website->url, 'Status Live Google Indexing: DE-INDEXED'],
                    array_map(fn (string $issue): string => '- '.$issue, $issues)
                )),
            ]);
        } elseif ($audit['has_noindex'] || ! $audit['robots_allowed'] || ! $audit['is_indexable']) {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                'category' => 'indexing_blocked',
                'http_code' => $audit['http_status'] ? (string) $audit['http_status'] : 'NOINDEX',
                'response_time_ms' => $elapsedMs,
                'initial_url' => $website->url,
                'technical_log' => implode("\n", array_merge(
                    ['Target: '.$website->url, 'Pemeriksaan SEO & Indexing mendeteksi pemblokiran:'],
                    array_map(fn (string $issue): string => '- '.$issue, $issues)
                )),
            ]);
        } else {
            $this->incidentService->resolveTargetIncidents(
                'website',
                $website->id,
                $targetDisplay,
                'SEO & Indexing kembali normal',
                ['indexing_blocked', 'seo_deindexed']
            );
        }

        return $website->fresh();
    }

    /**
     * Decision tree combining technical pre-audit findings and GSC / SERP verification results.
     *
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>|null  $gscResult
     * @param  array<string, mixed>|null  $serpResult
     * @return array{
     *     index_status: string,
     *     is_indexable: bool,
     *     canonical_matches: bool,
     *     canonical_url: string|null,
     *     last_verdict: string|null,
     *     coverage_state: string|null,
     *     blocking_reason: string|null,
     *     last_crawl_time: Carbon|null,
     *     diagnosis_summary: string,
     *     recommended_action: string
     * }
     */
    public function evaluateIndexDiagnosis(
        SeoUrl $seoUrl,
        array $audit,
        ?array $gscResult,
        ?array $serpResult,
        string $methodUsed
    ): array {
        $previousStatus = (string) $seoUrl->index_status;
        $blockingReasons = is_array($audit['blocking_reasons'] ?? null) ? $audit['blocking_reasons'] : [];
        $canonicalMatches = (bool) ($audit['canonical_matches'] ?? true);
        $canonicalUrl = $audit['canonical_url'] ?? null;
        $lastCrawlTime = $seoUrl->last_crawl_time;
        $coverageState = null;
        $lastVerdict = $seoUrl->last_verdict;

        // Incorporate GSC URL-level signals if GSC API succeeded
        $gscTechnicalBlock = false;
        $gscCanonicalNote = null;

        if ($gscResult !== null && ($gscResult['ok'] ?? false) === true) {
            $lastVerdict = $gscResult['verdict'] ?? null;
            $coverageState = $gscResult['coverage_state'] ?? null;
            $lastCrawlTime = $gscResult['last_crawl_time'] ?? $lastCrawlTime;

            if (($gscResult['robots_txt_state'] ?? null) === 'DISALLOWED') {
                $gscTechnicalBlock = true;
                $blockingReasons[] = 'GSC melaporkan robotsTxtState: DISALLOWED.';
            }

            $indexingState = (string) ($gscResult['indexing_state'] ?? '');
            if (str_starts_with($indexingState, 'BLOCKED_')) {
                $gscTechnicalBlock = true;
                $blockingReasons[] = sprintf('GSC melaporkan indexingState: %s.', $indexingState);
            }

            $pageFetch = (string) ($gscResult['page_fetch_state'] ?? '');
            if (in_array($pageFetch, ['SOFT_404', 'NOT_FOUND', 'REDIRECT_ERROR', 'SERVER_ERROR'], true)) {
                $gscTechnicalBlock = true;
                $blockingReasons[] = sprintf('GSC melaporkan pageFetchState: %s.', $pageFetch);
            }

            $googleCanonical = trim((string) ($gscResult['google_canonical'] ?? ''));
            $userCanonical = trim((string) ($gscResult['user_canonical'] ?? ''));
            if ($canonicalUrl === null && $userCanonical !== '') {
                $canonicalUrl = $userCanonical;
            }

            if ($googleCanonical !== '' && $userCanonical !== '') {
                $gCanonicalNorm = $this->technicalAuditService->normalizeForComparison($googleCanonical);
                $uCanonicalNorm = $this->technicalAuditService->normalizeForComparison($userCanonical);
                if ($gCanonicalNorm !== $uCanonicalNorm) {
                    $canonicalMatches = false;
                    $gscCanonicalNote = sprintf('Google memilih canonical %s berbeda dari user canonical (%s).', $googleCanonical, $userCanonical);
                    if ($lastVerdict !== 'PASS') {
                        $gscTechnicalBlock = true;
                        $blockingReasons[] = $gscCanonicalNote;
                    }
                }
            }
        }

        $blockingReasons = array_values(array_unique($blockingReasons));
        $isTechnicallyIndexable = (bool) ($audit['is_indexable'] ?? false) && ! $gscTechnicalBlock && $canonicalMatches;

        // Branch 1: Technical blockers prevent indexing
        if (! $isTechnicallyIndexable) {
            $primaryReason = $blockingReasons[0] ?? 'Terdeteksi hambatan teknis SEO pada halaman.';

            return [
                'index_status' => 'blocked_technical',
                'is_indexable' => false,
                'canonical_matches' => $canonicalMatches,
                'canonical_url' => $canonicalUrl,
                'last_verdict' => $lastVerdict,
                'coverage_state' => $coverageState ?: 'Diblokir Teknis SEO',
                'blocking_reason' => mb_substr($primaryReason, 0, 250),
                'last_crawl_time' => $lastCrawlTime,
                'diagnosis_summary' => implode(' ', $blockingReasons),
                'recommended_action' => $this->buildTechnicalFixAdvice($audit, $canonicalMatches, $gscResult),
            ];
        }

        $metadataSuffix = $this->buildMetadataNote($audit);

        // Branch 2: GSC URL Inspection API
        if ($methodUsed === 'gsc_api' && $gscResult !== null) {
            if (($gscResult['ok'] ?? false) !== true) {
                $apiError = (string) ($gscResult['error'] ?? 'Gagal menghubungi Google Search Console API.');
                $fallbackStatus = $previousStatus === 'pending' || $previousStatus === '' ? 'pending' : $previousStatus;

                return [
                    'index_status' => $fallbackStatus,
                    'is_indexable' => true,
                    'canonical_matches' => true,
                    'canonical_url' => $canonicalUrl,
                    'last_verdict' => $lastVerdict,
                    'coverage_state' => 'Error GSC API (HTTP '.($gscResult['http_status'] ?? '-').')',
                    'blocking_reason' => mb_substr($apiError, 0, 250),
                    'last_crawl_time' => $lastCrawlTime,
                    'diagnosis_summary' => 'Pra-audit teknis lulus (200 OK, indexable), namun cek GSC API gagal: '.$apiError,
                    'recommended_action' => $this->buildGscErrorAdvice($gscResult['http_status'] ?? null, $apiError),
                ];
            }

            $isPass = $lastVerdict === 'PASS' || $coverageState === 'Submitted and indexed';
            if ($isPass) {
                $summary = sprintf(
                    'Terverifikasi RESMI oleh Google Search Console (%s). Seluruh pra-audit teknis (HTTP 200, robots.txt, meta, canonical) valid.',
                    $coverageState ?: 'PASS'
                );
                if ($gscCanonicalNote !== null) {
                    $summary .= ' Catatan: '.$gscCanonicalNote;
                }
                if ($metadataSuffix !== '') {
                    $summary .= ' '.$metadataSuffix;
                }

                return [
                    'index_status' => 'indexed',
                    'is_indexable' => true,
                    'canonical_matches' => $canonicalMatches,
                    'canonical_url' => $canonicalUrl,
                    'last_verdict' => $lastVerdict ?: 'PASS',
                    'coverage_state' => $coverageState ?: 'Submitted and indexed',
                    'blocking_reason' => null,
                    'last_crawl_time' => $lastCrawlTime,
                    'diagnosis_summary' => $summary,
                    'recommended_action' => 'Aman. Pertahankan struktur internal link, sitemap.xml, dan pantau perubahan meta/canonical secara berkala.',
                ];
            }

            $wasPreviouslyIndexed = $previousStatus === 'indexed' || $previousStatus === 'deindexed';
            $nextStatus = $wasPreviouslyIndexed ? 'deindexed' : 'not_indexed_yet';

            $summary = $nextStatus === 'deindexed'
                ? sprintf(
                    'DE-INDEX TERDETEKSI oleh GSC API (%s, verdict: %s). URL sebelumnya terindeks namun saat ini tidak lolos indeks.',
                    $coverageState ?: 'Not indexed',
                    $lastVerdict ?: 'FAIL'
                )
                : sprintf(
                    'Teknis 100%% valid (200 OK, indexable), namun belum terindeks menurut GSC (%s).',
                    $coverageState ?: ($lastVerdict ?: 'Belum terindeks')
                );

            if ($metadataSuffix !== '') {
                $summary .= ' '.$metadataSuffix;
            }

            return [
                'index_status' => $nextStatus,
                'is_indexable' => true,
                'canonical_matches' => true,
                'canonical_url' => $canonicalUrl,
                'last_verdict' => $lastVerdict ?: 'FAIL',
                'coverage_state' => $coverageState ?: 'Not indexed',
                'blocking_reason' => null,
                'last_crawl_time' => $lastCrawlTime,
                'diagnosis_summary' => $summary,
                'recommended_action' => $this->buildNotIndexedAdvice($coverageState, (bool) ($audit['in_sitemap'] ?? $seoUrl->in_sitemap), $nextStatus === 'deindexed'),
            ];
        }

        // Branch 3: SERP API (Indicative site:)
        if ($methodUsed === 'serper' && $serpResult !== null) {
            $providerLabel = strtoupper((string) ($serpResult['provider'] ?? 'SERP'));

            if (($serpResult['ok'] ?? false) !== true) {
                $apiError = (string) ($serpResult['error'] ?? 'Gagal menghubungi SERP API.');
                $fallbackStatus = $previousStatus === 'pending' || $previousStatus === '' ? 'pending' : $previousStatus;

                return [
                    'index_status' => $fallbackStatus,
                    'is_indexable' => true,
                    'canonical_matches' => true,
                    'canonical_url' => $canonicalUrl,
                    'last_verdict' => $lastVerdict,
                    'coverage_state' => 'Error SERP API',
                    'blocking_reason' => mb_substr($apiError, 0, 250),
                    'last_crawl_time' => $lastCrawlTime,
                    'diagnosis_summary' => 'Pra-audit teknis lulus (200 OK, indexable), namun cek Indikatif SERP gagal: '.$apiError,
                    'recommended_action' => 'Periksa kuota dan validitas SERPER_API_KEY / SERPAPI_KEY di file .env.',
                ];
            }

            if (($serpResult['found'] ?? false) === true) {
                $positionText = $serpResult['position'] !== null ? ' (posisi #'.$serpResult['position'].')' : '';
                $summary = sprintf(
                    'Indikatif SERP (%s site:)%s: URL ditemukan pada hasil pencarian organic. Bukan verifikasi resmi Google Search Console.',
                    $providerLabel,
                    $positionText
                );
                if ($metadataSuffix !== '') {
                    $summary .= ' '.$metadataSuffix;
                }

                return [
                    'index_status' => 'indexed',
                    'is_indexable' => true,
                    'canonical_matches' => true,
                    'canonical_url' => $canonicalUrl,
                    'last_verdict' => 'SERP_FOUND',
                    'coverage_state' => 'Indikatif SERP (site:): Ditemukan di hasil organic',
                    'blocking_reason' => null,
                    'last_crawl_time' => $lastCrawlTime,
                    'diagnosis_summary' => $summary,
                    'recommended_action' => 'Aman (indikatif SERP). Untuk kepastian crawl & coverage resmi, hubungkan Google Search Console Service Account JSON.',
                ];
            }

            $wasPreviouslyIndexed = $previousStatus === 'indexed' || $previousStatus === 'deindexed';
            $nextStatus = $wasPreviouslyIndexed ? 'deindexed' : 'not_indexed_yet';

            $summary = $nextStatus === 'deindexed'
                ? sprintf(
                    'DE-INDEX INDIKATIF SERP (%s site:): URL sebelumnya terindeks namun tidak ditemukan lagi di hasil organic (bukan verifikasi resmi GSC).',
                    $providerLabel
                )
                : sprintf(
                    'Teknis 100%% valid (200 OK, indexable). Indikatif SERP (%s site:) belum menemukan URL di hasil organic (bukan verifikasi resmi GSC).',
                    $providerLabel
                );

            if ($metadataSuffix !== '') {
                $summary .= ' '.$metadataSuffix;
            }

            return [
                'index_status' => $nextStatus,
                'is_indexable' => true,
                'canonical_matches' => true,
                'canonical_url' => $canonicalUrl,
                'last_verdict' => 'SERP_NOT_FOUND',
                'coverage_state' => 'Indikatif SERP (site:): Tidak ditemukan di hasil organic',
                'blocking_reason' => null,
                'last_crawl_time' => $lastCrawlTime,
                'diagnosis_summary' => $summary,
                'recommended_action' => $this->buildNotIndexedAdvice(null, (bool) ($audit['in_sitemap'] ?? $seoUrl->in_sitemap), $nextStatus === 'deindexed'),
            ];
        }

        // Branch 4: Technical audit only (GSC / SERP not configured or skipped)
        $fallbackStatus = $previousStatus === 'indexed' ? 'indexed' : 'pending';

        $summary = 'Pra-audit teknis lulus (200 OK, bebas noindex/robots, canonical valid), namun verifikasi Live Indexing belum dijalankan karena kredensial GSC Service Account maupun SERPER_API_KEY/SERPAPI_KEY belum terkonfigurasi.';
        if ($metadataSuffix !== '') {
            $summary .= ' '.$metadataSuffix;
        }

        return [
            'index_status' => $fallbackStatus,
            'is_indexable' => true,
            'canonical_matches' => true,
            'canonical_url' => $canonicalUrl,
            'last_verdict' => $lastVerdict,
            'coverage_state' => 'Menunggu Konfigurasi GSC API / SERP API',
            'blocking_reason' => null,
            'last_crawl_time' => $lastCrawlTime,
            'diagnosis_summary' => $summary,
            'recommended_action' => 'Tambahkan Google Search Console Service Account JSON pada properti ini (atau isi SERPER_API_KEY / SERPAPI_KEY di .env) untuk memverifikasi status live index.',
        ];
    }

    /**
     * Trigger WhatsApp Fonnte alert strictly on critical state transitions (anti-spam):
     * indexed -> deindexed, or sudden noindex / HTTP >= 400 / robots block.
     *
     * @param  array<string, mixed>  $audit
     * @return array{sent: bool, reason: string}
     */
    public function dispatchCriticalAlertIfNeeded(
        SeoUrl $seoUrl,
        SeoIndexCheck $check,
        string $previousStatus,
        array $audit
    ): array {
        $isCriticalDeindex = $check->index_status === 'deindexed' && $previousStatus !== 'deindexed';
        $isCriticalTechnicalBlock = $check->index_status === 'blocked_technical'
            && $previousStatus !== 'blocked_technical'
            && (
                (bool) ($audit['has_noindex'] ?? false)
                || (($audit['http_status'] ?? null) !== null && (int) $audit['http_status'] >= 400)
                || ! ((bool) ($audit['robots_allowed'] ?? true))
            );

        if (! $isCriticalDeindex && ! $isCriticalTechnicalBlock) {
            return ['sent' => false, 'reason' => 'Tidak ada transisi kritis yang memerlukan alert WhatsApp.'];
        }

        $heading = $isCriticalDeindex
            ? 'URL Terdeteksi DE-INDEX dari Mesin Pencari'
            : 'Halaman Terblokir Kritis (noindex / Error HTTP / robots.txt)';

        $detailLines = [
            'URL: '.$seoUrl->url,
            'Metode: '.match ($check->method_used) {
                'gsc_api' => 'GSC URL Inspection API (Resmi)',
                'serper' => 'SERP API Indikatif (site:)',
                default => 'Pra-Audit Teknis HTTP/HTML',
            },
            'HTTP Status: '.($check->http_status ?? 'Timeout / Error'),
            'Diagnosa: '.$check->diagnosis_summary,
            'Saran: '.$check->recommended_action,
        ];

        try {
            return $this->fonnteService->sendSeoAlert(
                $seoUrl->url,
                (int) $seoUrl->id,
                $heading,
                $detailLines
            );
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim alert SEO ke Fonnte.', ['error' => $e->getMessage()]);

            return ['sent' => false, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Resolve verification method respecting preferred_method & technical health to preserve API quota.
     *
     * @param  array<string, mixed>  $audit
     */
    protected function resolveMethodForProperty(SeoProperty $property, array $audit): string
    {
        if (! ($audit['is_indexable'] ?? false)) {
            return 'technical_only';
        }

        $preferred = (string) ($property->preferred_method ?: 'auto');

        if ($preferred === 'gsc_api') {
            return 'gsc_api';
        }

        if ($preferred === 'serper') {
            return 'serper';
        }

        if ($property->hasGscCredentials() && $property->remainingDailyGscQuota() > 0) {
            return 'gsc_api';
        }

        if ($this->serperService->isConfigured()) {
            return 'serper';
        }

        return 'technical_only';
    }

    /**
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>|null  $gscResult
     */
    protected function buildTechnicalFixAdvice(array $audit, bool $canonicalMatches, ?array $gscResult): string
    {
        $steps = [];

        if (($audit['has_noindex'] ?? false) === true) {
            $steps[] = sprintf(
                'Hapus directive noindex/none pada %s agar Googlebot diizinkan mengindeks halaman.',
                $audit['noindex_source'] ?? 'tag meta/header'
            );
        }

        if (($audit['robots_allowed'] ?? true) === false) {
            $steps[] = sprintf(
                'Perbarui aturan di /robots.txt (%s) supaya Googlebot tidak terblokir.',
                $audit['robots_rule_detail'] ?? 'izinkan path terkait'
            );
        }

        $status = $audit['http_status'] ?? null;
        if ($status === null) {
            $steps[] = 'Pastikan domain/URL dapat diakses publik tanpa timeout atau error SSL.';
        } elseif ($status >= 400) {
            $steps[] = sprintf('Perbaiki endpoint server yang mengembalikan HTTP %d hingga stabil HTTP 200 OK.', $status);
        }

        if (($audit['is_redirected'] ?? false) === true) {
            $steps[] = sprintf('Halaman dialihkan ke %s. Ganti URL target pemantauan atau jadikan respons langsung 200 OK.', $audit['final_url'] ?? '-');
        }

        if (! $canonicalMatches) {
            $steps[] = 'Pastikan tag <link rel="canonical"> menunjuk ke dirinya sendiri (self-referencing canonical) jika halaman ini memang ingin diindeks terpisah.';
        }

        if ($steps === [] && $gscResult !== null && ($gscResult['ok'] ?? false) === true) {
            $steps[] = sprintf('Perbaiki kendala teknis GSC (%s / %s) lalu lakukan Validate Fix / Request Indexing.', $gscResult['indexing_state'] ?? '-', $gscResult['page_fetch_state'] ?? '-');
        }

        return $steps !== []
            ? implode(' ', $steps)
            : 'Perbaiki hambatan teknis di atas, pastikan halaman merespons 200 OK tanpa noindex/blocking, lalu cek ulang.';
    }

    protected function buildNotIndexedAdvice(?string $coverageState, bool $inSitemap, bool $isDeindexed): string
    {
        $stateLower = strtolower((string) $coverageState);
        $parts = [];

        if ($isDeindexed) {
            $parts[] = 'Periksa Google Search Console -> Pages / Manual Actions untuk memastikan tidak ada penurunan kualitas atau masalah duplikat konten.';
        }

        if (str_contains($stateLower, 'crawled - currently not indexed')) {
            $parts[] = 'Google sudah meng-crawl tetapi belum memasukkan ke indeks: tingkatkan kedalaman/keunikan konten, tambah internal link dari halaman utama, lalu submit ulang.';
        } elseif (str_contains($stateLower, 'discovered - currently not indexed')) {
            $parts[] = 'Google menemukan URL tetapi menunda crawl: optimalkan kecepatan TTFB server, perkuat internal link, dan ajukan Request Indexing di GSC.';
        } else {
            $parts[] = 'Ajukan Request Indexing di Google Search Console URL Inspection.';
        }

        if (! $inSitemap) {
            $parts[] = 'Masukkan URL ini ke sitemap.xml agar lebih cepat ditemukan Googlebot.';
        }

        return implode(' ', $parts);
    }

    protected function buildGscErrorAdvice(?int $httpStatus, string $apiError): string
    {
        if ($httpStatus === 403) {
            return 'Buka Google Search Console -> Settings -> Users and permissions pada properti tersebut, lalu tambahkan email Service Account sebagai Owner.';
        }

        if ($httpStatus === 429) {
            return 'Batas kuota GSC API (2.000/hari atau ~600/menit) tercapai. Gunakan opsi --limit pada seo:check-indexing atau tunggu reset kuota.';
        }

        return 'Periksa kembali konfigurasi GSC Site URL dan Service Account JSON: '.$apiError;
    }

    /**
     * @param  array<string, mixed>  $audit
     */
    protected function buildMetadataNote(array $audit): string
    {
        $missing = [];
        if (empty($audit['title'])) {
            $missing[] = '<title> kosong';
        }
        if (! ($audit['has_meta_description'] ?? false)) {
            $missing[] = '<meta name="description"> kosong';
        }

        if ($missing === []) {
            return '';
        }

        return 'Catatan metadata on-page: '.implode(' dan ', $missing).'.';
    }
}
