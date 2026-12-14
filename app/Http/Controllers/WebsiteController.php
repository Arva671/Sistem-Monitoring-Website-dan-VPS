<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWebsiteRequest;
use App\Http\Requests\UpdateWebsiteRequest;
use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\WebsiteResource;
use App\Jobs\RunMonitoringCheckJob;
use App\Models\ErrorLog;
use App\Models\SeoCwvCheck;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\VpsServer;
use App\Models\Website;
use App\Services\CoreWebVitalsService;
use App\Services\GoogleSearchConsoleService;
use App\Services\IncidentService;
use App\Services\SeoIndexingService;
use App\Services\SeoUrlDiscoveryService;
use App\Services\VpsMonitorService;
use App\Services\WebsiteMonitorService;
use App\Support\MonitorFormat;
use App\Support\MonitorHttp;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WebsiteController extends Controller
{
    protected SeoUrlDiscoveryService $seoUrlDiscoveryService;

    public function __construct(
        protected WebsiteMonitorService $websiteMonitorService,
        protected VpsMonitorService $vpsMonitorService,
        protected IncidentService $incidentService,
        protected SeoIndexingService $seoIndexingService,
        protected GoogleSearchConsoleService $gscService,
        protected CoreWebVitalsService $cwvService,
        ?SeoUrlDiscoveryService $seoUrlDiscoveryService = null
    ) {
        $this->seoUrlDiscoveryService = $seoUrlDiscoveryService ?? app(SeoUrlDiscoveryService::class);
    }

    public function index(Request $request): View
    {
        $perPageParam = $request->string('per_page')->toString();
        $allowedPerPage = ['25', '50', '100', 'all'];
        if (! in_array($perPageParam, $allowedPerPage, true)) {
            $perPageParam = '25';
        }
        $perPage = $perPageParam === 'all' ? 1000 : (int) $perPageParam;

        $gscWindowStart = now()->subDays(30)->toDateString();

        $query = Website::query()
            ->with([
                'seoProperty' => function ($q) use ($gscWindowStart): void {
                    $q->withCount([
                        'urls',
                        'urls as sitemap_removed_count' => fn ($uq) => $uq->where('is_removed_from_sitemap', true),
                    ])->with([
                        'cwvChecks' => fn ($cq) => $cq->where('strategy', 'mobile')->latest('checked_at'),
                        'gscDailyMetrics' => fn ($mq) => $mq->where('metric_date', '>=', $gscWindowStart)->orderBy('metric_date'),
                    ]);
                },
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $category = $request->string('category')->toString();
        if (in_array($category, ['live_only', 'live_and_system', 'live_and_indexing'], true)) {
            $query->where('check_category', $category);
        } else {
            $category = '';
        }

        $status = $request->string('status')->toString();
        if ($status === 'normal') {
            $query->where('live_status', 'online')
                ->where(function (Builder $q): void {
                    $q->whereNotIn('check_category', ['live_and_system', 'live_and_indexing'])
                        ->orWhere('login_status', '!=', 'failed');
                });
        } elseif ($status === 'problem') {
            $query->where(function (Builder $q): void {
                $q->whereIn('live_status', ['down', 'redirect'])
                    ->orWhere(function (Builder $sub): void {
                        $sub->whereIn('check_category', ['live_and_system', 'live_and_indexing'])
                            ->where('login_status', 'failed');
                    });
            });
        } elseif ($status === 'pending') {
            $query->where('live_status', 'pending');
        } else {
            $status = '';
        }

        $search = trim($request->string('search')->toString());
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->whereLike('name', $term, caseSensitive: false)
                    ->orWhereLike('url', $term, caseSensitive: false)
                    ->orWhereLike('tech_stack', $term, caseSensitive: false);
            });
        }

        $paginator = $query->paginate($perPage)->withQueryString();
        $websiteModels = $paginator->getCollection();
        $websites = WebsiteResource::collection($websiteModels)->resolve();
        $websiteModelsById = $websiteModels->keyBy('id');
        $websiteIds = $websiteModels->pluck('id');

        $latestLogsByWebsite = [];
        if ($websiteIds->isNotEmpty()) {
            $logs = ErrorLog::query()
                ->where('target_type', 'website')
                ->whereIn('target_id', $websiteIds)
                ->orderByDesc('last_occurred_at')
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->get();

            foreach ($logs as $log) {
                if (! isset($latestLogsByWebsite[$log->target_id])) {
                    $latestLogsByWebsite[$log->target_id] = ErrorLogResource::make($log)->resolve();
                }
            }
        }

        $mainSeoUrlByProp = [];
        $sampleUrlsByProp = [];
        if ($perPageParam !== 'all' && $websiteModels->isNotEmpty()) {
            $indexingPropIds = [];
            $mainHashesByProp = [];
            foreach ($websiteModels as $wm) {
                if ($wm->check_category === 'live_and_indexing' && $wm->seoProperty) {
                    $pid = (int) $wm->seoProperty->id;
                    $indexingPropIds[] = $pid;
                    $mainHashesByProp[$pid] = SeoUrl::makeUrlHash(SeoUrl::normalizeStoredUrl((string) $wm->url));
                }
            }

            if ($indexingPropIds !== []) {
                $placeholders = implode(',', array_fill(0, count($indexingPropIds), '?'));
                $topTenIds = DB::table(DB::raw("(SELECT id, seo_property_id, ROW_NUMBER() OVER (PARTITION BY seo_property_id ORDER BY id ASC) AS rn FROM seo_urls WHERE seo_property_id IN ({$placeholders})) AS ranked"))
                    ->addBinding($indexingPropIds, 'select')
                    ->where('rn', '<=', 10)
                    ->pluck('id')
                    ->all();

                $sampleModels = $topTenIds !== []
                    ? SeoUrl::query()->whereIn('id', $topTenIds)->orderBy('id')->get()
                    : collect();

                foreach ($sampleModels as $su) {
                    $sampleUrlsByProp[(int) $su->seo_property_id][] = $su;
                }

                $uniqueHashes = array_values(array_unique(array_values($mainHashesByProp)));
                $mainCandidates = SeoUrl::query()
                    ->whereIn('seo_property_id', $indexingPropIds)
                    ->whereIn('url_hash', $uniqueHashes)
                    ->with('latestCheck')
                    ->get();

                foreach ($mainCandidates as $mc) {
                    $pid = (int) $mc->seo_property_id;
                    if (($mainHashesByProp[$pid] ?? null) === $mc->url_hash) {
                        $mainSeoUrlByProp[$pid] = $mc;
                    }
                }

                // Fallback main URL to first sample URL (batch-load its latestCheck if missing)
                $missingMainIds = [];
                foreach ($indexingPropIds as $pid) {
                    if (! isset($mainSeoUrlByProp[$pid]) && ! empty($sampleUrlsByProp[$pid][0])) {
                        $firstSample = $sampleUrlsByProp[$pid][0];
                        $mainSeoUrlByProp[$pid] = $firstSample;
                        $missingMainIds[] = $firstSample->id;
                    }
                }
                if ($missingMainIds !== []) {
                    $loadedMissing = SeoUrl::query()->whereIn('id', $missingMainIds)->with('latestCheck')->get()->keyBy('id');
                    foreach ($indexingPropIds as $pid) {
                        if (isset($mainSeoUrlByProp[$pid]) && $loadedMissing->has($mainSeoUrlByProp[$pid]->id)) {
                            $mainSeoUrlByProp[$pid] = $loadedMissing->get($mainSeoUrlByProp[$pid]->id);
                        }
                    }
                }
            }
        }

        $debugPayloads = [];
        foreach ($websites as $website) {
            $wid = $website['id'];
            $model = $websiteModelsById->get($wid);
            $pid = $model?->seoProperty?->id ? (int) $model->seoProperty->id : null;
            $seoDetail = ($perPageParam !== 'all' && $model)
                ? $this->buildSeoDetailPayload(
                    $model,
                    $pid !== null ? ($mainSeoUrlByProp[$pid] ?? null) : null,
                    $pid !== null ? collect($sampleUrlsByProp[$pid] ?? []) : null
                )
                : null;

            if (isset($latestLogsByWebsite[$wid])) {
                $debugPayloads[$wid] = array_merge($latestLogsByWebsite[$wid], [
                    'seo_detail' => $seoDetail,
                ]);
            } else {
                $isHealthy = $website['live_status'] === 'online' && ! $website['is_problematic'];
                $debugPayloads[$wid] = [
                    'id' => null,
                    'target_type' => 'website',
                    'target_id' => $wid,
                    'target_name' => $website['domain'] ?: $website['name'],
                    'category' => 'website_down',
                    'category_label' => $isHealthy ? 'Status Normal' : 'Belum Ada Log Insiden',
                    'category_tone' => $isHealthy ? 'tone-ok' : 'tone-neutral',
                    'http_code' => $website['http_status'] ? $website['http_status'].' OK' : 'N/A',
                    'http_is_error' => false,
                    'formatted_response_time' => $website['response_time_ms'] !== null
                        ? MonitorFormat::responseTime((int) $website['response_time_ms'])
                        : 'N/A',
                    'initial_url' => $website['url'],
                    'redirect_url' => $website['redirect_target_url'],
                    'ai_summary' => null,
                    'ai_analyzed_at' => null,
                    'formatted_ai_analyzed_at' => null,
                    'wa_sent' => false,
                    'status' => 'resolved',
                    'formatted_occurred_drawer' => $website['last_checked_at']
                        ? MonitorFormat::drawerTimestamp($website['last_checked_at'])
                        : 'Belum pernah dicek',
                    'technical_log_lines' => [
                        'Target URL: '.$website['url'],
                        'Kategori Cek: '.match ($website['check_category']) {
                            'live_and_system' => 'Live + Fungsi Sistem',
                            'live_and_indexing' => 'Live + Indexing',
                            default => 'Live Saja',
                        },
                        $website['last_checked_at']
                            ? sprintf('Status Terakhir: HTTP %s (%d ms) — Tidak ditemukan insiden.', $website['http_status'] ?: 200, $website['response_time_ms'] ?? 0)
                            : 'Target belum pernah diperiksa. Klik "Cek Ulang Target" untuk memulai.',
                    ],
                    'seo_detail' => $seoDetail,
                ];
            }
        }

        $filters = [
            'search' => $search,
            'category' => $category,
            'status' => $status,
            'per_page' => $perPageParam,
        ];

        $metaAgg = Website::query()
            ->selectRaw("COUNT(*) AS total_count, SUM(CASE WHEN check_category = 'live_and_indexing' THEN 1 ELSE 0 END) AS indexing_count")
            ->first();

        $meta = [
            'total' => (int) ($metaAgg?->total_count ?? 0),
            'filtered' => $paginator->total(),
            'indexing_count' => (int) ($metaAgg?->indexing_count ?? 0),
        ];

        $serpConfig = [
            'pagespeed_configured' => $this->cwvService->isApiKeyConfigured(),
        ];

        return view('websites.index', compact('websites', 'paginator', 'debugPayloads', 'filters', 'meta', 'serpConfig'));
    }

    public function store(StoreWebsiteRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $rawInputUrl = trim((string) $validated['url']);
        $normalizedHomeUrl = MonitorHttp::deriveContentHomepageUrl($rawInputUrl);
        if (MonitorHttp::isXmlSitemapUrl($rawInputUrl) && empty($validated['sitemap_url'])) {
            $validated['sitemap_url'] = $rawInputUrl;
        }
        $validated['url'] = $normalizedHomeUrl;

        $isSystemCheck = $validated['check_category'] === 'live_and_system';
        $hasSecondaryCheck = in_array($validated['check_category'], ['live_and_system', 'live_and_indexing'], true);
        $techStack = ! empty($validated['tech_stack'])
            ? $validated['tech_stack']
            : $this->websiteMonitorService->detectTechStackForUrl($validated['url']);

        $website = Website::query()->create([
            'name' => $validated['name'],
            'url' => $validated['url'],
            'tech_stack' => $techStack,
            'check_category' => $validated['check_category'],
            'login_endpoint_url' => $isSystemCheck ? ($validated['login_endpoint_url'] ?? null) : null,
            'dummy_email' => $isSystemCheck ? ($validated['dummy_email'] ?? null) : null,
            'dummy_password' => $isSystemCheck ? ($validated['dummy_password'] ?? null) : null,
            'check_interval_minutes' => (int) $validated['check_interval_minutes'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'is_maintenance' => (bool) ($validated['is_maintenance'] ?? false),
            'expected_keyword' => $validated['expected_keyword'] ?? null,
            'live_status' => 'pending',
            'content_status' => 'pending',
            'login_status' => $hasSecondaryCheck ? 'pending' : 'na',
        ]);

        if ($validated['check_category'] === 'live_and_indexing') {
            $this->syncWebsiteSeoProperty($website, $request, $validated);
            try {
                $this->seoUrlDiscoveryService->discoverForWebsite($website);
            } catch (\Throwable) {
                // Jangan menggagalkan penyimpanan website jika discovery sementara timeout
            }
        }

        return redirect()->route('websites.index')->with('success', 'Target website berhasil ditambahkan.');
    }

    public function update(UpdateWebsiteRequest $request, Website $website): RedirectResponse
    {
        $validated = $request->validated();
        $rawInputUrl = trim((string) $validated['url']);
        $normalizedHomeUrl = MonitorHttp::deriveContentHomepageUrl($rawInputUrl);
        if (MonitorHttp::isXmlSitemapUrl($rawInputUrl) && empty($validated['sitemap_url'])) {
            $validated['sitemap_url'] = $rawInputUrl;
        }
        $validated['url'] = $normalizedHomeUrl;

        $isSystemCheck = $validated['check_category'] === 'live_and_system';

        $payload = [
            'name' => $validated['name'],
            'url' => $validated['url'],
            'tech_stack' => $validated['tech_stack'] ?? null,
            'check_category' => $validated['check_category'],
            'check_interval_minutes' => (int) $validated['check_interval_minutes'],
            'is_active' => (bool) ($validated['is_active'] ?? $website->is_active),
            'is_maintenance' => (bool) ($validated['is_maintenance'] ?? $website->is_maintenance),
            'expected_keyword' => $validated['expected_keyword'] ?? null,
        ];

        if ($isSystemCheck) {
            $payload['login_endpoint_url'] = $validated['login_endpoint_url'] ?? null;
            $payload['dummy_email'] = $validated['dummy_email'] ?? null;
            if (! empty($validated['dummy_password'])) {
                $payload['dummy_password'] = $validated['dummy_password'];
            }
            if ($website->login_status === 'na') {
                $payload['login_status'] = 'pending';
            }
        } elseif ($validated['check_category'] === 'live_and_indexing') {
            $payload['login_endpoint_url'] = null;
            $payload['dummy_email'] = null;
            $payload['dummy_password'] = null;
            if ($website->login_status === 'na' || $website->check_category !== 'live_and_indexing') {
                $payload['login_status'] = 'pending';
            }
        } else {
            $payload['login_endpoint_url'] = null;
            $payload['dummy_email'] = null;
            $payload['dummy_password'] = null;
            $payload['login_status'] = 'na';
        }

        $website->update($payload);

        if ($validated['check_category'] === 'live_and_indexing') {
            $property = $this->syncWebsiteSeoProperty($website->fresh(), $request, $validated);
            if (! app()->runningUnitTests() && $property->urls()->count() <= 1) {
                try {
                    $this->seoUrlDiscoveryService->discoverForWebsite($website->fresh());
                } catch (\Throwable) {
                    // Jangan menggagalkan update konfigurasi bila target sedang lambat
                }
            }
        } else {
            SeoProperty::query()
                ->where('website_id', $website->id)
                ->update(['is_active' => false]);
        }

        return redirect()->route('websites.index')->with('success', 'Konfigurasi target website berhasil diperbarui.');
    }

    public function destroy(Website $website): RedirectResponse
    {
        $name = $website->name;
        $this->incidentService->detachDeletedTarget('website', $website->id);
        SeoProperty::query()->where('website_id', $website->id)->delete();
        $website->delete();

        return redirect()->route('websites.index')->with('success', 'Target website "'.$name.'" berhasil dihapus.');
    }

    public function check(Website $website): RedirectResponse
    {
        $checked = $this->websiteMonitorService->checkWebsite($website);

        if (! app()->runningUnitTests() && $checked->check_category === 'live_and_indexing') {
            $property = $this->ensureSeoPropertyForWebsite($checked);
            if ($property->urls()->count() <= 1) {
                $this->seoUrlDiscoveryService->discoverForWebsite($checked);
            }
        }

        return back()->with('success', 'Pengecekan website "'.$checked->name.'" selesai.');
    }

    public function discoverUrls(Request $request, Website $website): JsonResponse|RedirectResponse
    {
        $result = $this->seoUrlDiscoveryService->discoverForWebsite($website);

        if ($request->expectsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422);
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function listSeoUrls(Request $request, Website $website): JsonResponse
    {
        $property = $this->ensureSeoPropertyForWebsite($website);
        $this->seoUrlDiscoveryService->purgeXmlRowsFromProperty($property);

        // Auto-heal: if only homepage (<=1 URL) is stored and it hasn't synced in the last 2 minutes, re-discover automatically
        if (! app()->runningUnitTests()
            && $website->check_category === 'live_and_indexing'
            && $property->urls()->count() <= 1
            && (! $property->last_synced_at || $property->last_synced_at->lt(now()->subMinutes(2)))
        ) {
            try {
                $this->seoUrlDiscoveryService->discoverForWebsite($website);
                $property = $property->fresh();
            } catch (\Throwable) {
                // Keep modal responsive if target site is temporarily unreachable
            }
        }
        $statusFilter = $request->string('status')->toString();
        $search = trim($request->string('search')->toString());

        $baseQuery = SeoUrl::query()->where('seo_property_id', $property->id);

        [$summary, $newlyIndexedIds] = $this->buildSeoUrlsSummary($property->id);
        $newlyIndexedLookup = array_flip($newlyIndexedIds);

        $urls = (clone $baseQuery)
            ->with('latestCheck')
            ->when(
                $statusFilter === 'newly_indexed',
                fn (Builder $q) => $q->whereIn('id', $newlyIndexedIds === [] ? [-1] : $newlyIndexedIds)
            )
            ->when(
                in_array($statusFilter, ['indexed', 'indexable', 'not_indexed_yet', 'blocked_technical', 'deindexed', 'pending'], true),
                fn (Builder $q) => $q->where('index_status', $statusFilter)
            )
            ->when($search !== '', function (Builder $q) use ($search): void {
                $term = '%'.$search.'%';
                $q->where(function (Builder $sub) use ($term): void {
                    $sub->whereLike('url', $term, caseSensitive: false)
                        ->orWhereLike('blocking_reason', $term, caseSensitive: false)
                        ->orWhereLike('coverage_state', $term, caseSensitive: false);
                });
            })
            ->orderByRaw("CASE index_status WHEN 'deindexed' THEN 0 WHEN 'blocked_technical' THEN 1 WHEN 'not_indexed_yet' THEN 2 WHEN 'indexed' THEN 3 WHEN 'indexable' THEN 4 ELSE 5 END ASC")
            ->orderBy('id')
            ->limit(2000)
            ->get()
            ->map(fn (SeoUrl $url): array => $this->formatSeoUrlItem($website, $url, isset($newlyIndexedLookup[$url->id])))
            ->values()
            ->all();

        return response()->json([
            'ok' => true,
            'website' => [
                'id' => $website->id,
                'name' => $website->name,
                'url' => $website->url,
            ],
            'sitemap_urls' => $property->extractedSitemapUrls(),
            'summary' => $summary,
            'urls' => $urls,
        ]);
    }

    public function testGsc(Request $request, Website $website): JsonResponse|RedirectResponse
    {
        $property = $website->seoProperty;
        if (! $property || ! $property->hasGscCredentials()) {
            $msg = 'Kredensial Google Search Console (GSC Site URL & Service Account JSON) belum dikonfigurasi pada website ini.';

            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $result = $this->gscService->verifyConnection($property);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function syncSitemap(Website $website): RedirectResponse
    {
        $property = $this->ensureSeoPropertyForWebsite($website);
        $result = $this->seoIndexingService->syncSitemap($property);

        if ($result['error'] !== null) {
            return back()->with('error', $result['error']);
        }

        return back()->with(
            'success',
            sprintf(
                'Sitemap "%s" disinkronkan: %d baru, %d diperbarui, %d dihapus dari sitemap (total %d URL).',
                $website->name,
                $result['imported'],
                $result['updated'],
                $result['removed'] ?? 0,
                $result['total_found']
            )
        );
    }

    public function syncGscTrends(Website $website): RedirectResponse
    {
        $property = $website->seoProperty;
        if (! $property || ! $property->hasGscCredentials()) {
            return back()->with('error', 'Hubungkan Service Account JSON & GSC Site URL terlebih dahulu untuk menyinkronkan tren 28 hari.');
        }

        $result = $this->gscService->syncSearchAnalyticsTrends($property, 28);
        if (! $result['ok']) {
            return back()->with('error', $result['error'] ?: 'Gagal mengambil tren Search Analytics dari GSC.');
        }

        return back()->with(
            'success',
            sprintf(
                'Tren GSC 28 hari "%s" disinkronkan (%d hari, %s clicks, %s impressions).',
                $website->name,
                $result['synced_days'],
                number_format($result['total_clicks']),
                number_format($result['total_impressions'])
            )
        );
    }

    public function checkCwv(Website $website): RedirectResponse
    {
        $property = $this->ensureSeoPropertyForWebsite($website);
        if (! $this->cwvService->isApiKeyConfigured()) {
            return back()->with('error', 'PAGESPEED_API_KEY belum diisi pada file .env. Isi API key Google PageSpeed Insights v5 terlebih dahulu.');
        }

        $results = $this->cwvService->checkProperty($property, $website->url);
        $mobile = $results['mobile'];
        $desktop = $results['desktop'];

        return back()->with(
            'success',
            sprintf(
                'Core Web Vitals "%s" diperiksa — Mobile: %s (%s) | Desktop: %s (%s).',
                $website->name,
                $mobile->performance_score !== null ? $mobile->performance_score.'/100' : 'N/A',
                strtoupper($mobile->overall_status),
                $desktop->performance_score !== null ? $desktop->performance_score.'/100' : 'N/A',
                strtoupper($desktop->overall_status)
            )
        );
    }

    public function storeSeoUrls(Request $request, Website $website): JsonResponse|RedirectResponse
    {
        $request->validate([
            'urls_text' => ['nullable', 'string', 'max:2000000'],
            'urls_csv' => ['nullable', 'file', 'max:2048'],
        ]);

        $property = $this->ensureSeoPropertyForWebsite($website);
        $rawChunks = [];

        if ($request->hasFile('urls_csv') && $request->file('urls_csv')?->isValid()) {
            $csvContent = file_get_contents($request->file('urls_csv')->getRealPath());
            if (is_string($csvContent)) {
                $rawChunks[] = $csvContent;
            }
        }

        if (filled($request->input('urls_text'))) {
            $rawChunks[] = (string) $request->input('urls_text');
        }

        $candidates = $this->seoUrlDiscoveryService->extractCandidatesFromRawInput(
            implode("\n", $rawChunks),
            $website->url
        );

        $existingByHash = SeoUrl::query()
            ->where('seo_property_id', $property->id)
            ->get()
            ->keyBy('url_hash');

        $now = now();
        $toInsert = [];
        $imported = 0;

        foreach ($candidates as $item) {
            $normalized = SeoUrl::normalizeStoredUrl($item['url']);
            $hash = SeoUrl::makeUrlHash($normalized);
            if ($existingByHash->has($hash) || isset($toInsert[$hash])) {
                continue;
            }

            $toInsert[$hash] = [
                'seo_property_id' => $property->id,
                'url' => $normalized,
                'url_hash' => $hash,
                'source' => ! empty($item['in_sitemap']) ? 'sitemap' : 'manual',
                'index_status' => 'pending',
                'is_indexable' => true,
                'in_sitemap' => (bool) ($item['in_sitemap'] ?? false),
                'is_removed_from_sitemap' => false,
                'sitemap_lastmod' => $item['lastmod'] ?? null,
                'sitemap_priority' => $item['priority'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $imported++;
        }

        if ($toInsert !== []) {
            foreach (array_chunk(array_values($toInsert), 200) as $chunk) {
                SeoUrl::query()->insert($chunk);
            }
        }

        if ($imported > 0) {
            $property->update(['last_synced_at' => $now]);
        }

        $totalUrls = $property->urls()->count();
        $message = $candidates === []
            ? 'Tidak ditemukan URL valid yang cocok dengan domain ini. Pastikan yang di-paste adalah isi XML sitemap atau daftar URL website ini.'
            : sprintf('%d URL baru berhasil diimpor (%d URL valid terbaca, total %d URL tersimpan).', $imported, count($candidates), $totalUrls);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $candidates !== [],
                'imported' => $imported,
                'parsed' => count($candidates),
                'total_urls' => $totalUrls,
                'message' => $message,
            ], $candidates !== [] ? 200 : 422);
        }

        return back()->with($candidates !== [] ? 'success' : 'error', $message);
    }

    public function checkSeoUrl(Request $request, Website $website, SeoUrl $seoUrl): JsonResponse|RedirectResponse
    {
        $property = $website->seoProperty;
        if (! $property || (int) $seoUrl->seo_property_id !== (int) $property->id) {
            abort(404);
        }

        $check = $this->seoIndexingService->checkUrl($seoUrl);
        $freshUrl = $seoUrl->fresh(['latestCheck']);

        if ($request->expectsJson()) {
            [$summary, $newlyIndexedIds] = $this->buildSeoUrlsSummary($property->id);
            $targetModel = $freshUrl ?? $seoUrl;
            $item = $this->formatSeoUrlItem($website, $targetModel, in_array($targetModel->id, $newlyIndexedIds, true));

            return response()->json([
                'ok' => true,
                'item' => $item,
                'summary' => $summary,
                'message' => sprintf('Cek index selesai (%s — %s).', $item['path'], $item['status_label']),
            ]);
        }

        return back()->with(
            'success',
            sprintf('Audit SEO URL selesai (%s — %s).', $seoUrl->url, $check->index_status)
        );
    }

    public function exportSeo(Request $request): StreamedResponse
    {
        $websiteId = $request->integer('website_id');
        $filename = 'ardata-seo-indexing-'.now()->timezone('Asia/Jakarta')->format('Ymd-Hi').'.csv';

        $urls = SeoUrl::query()
            ->with(['property.website', 'latestCheck'])
            ->when($websiteId > 0, function (Builder $q) use ($websiteId): void {
                $q->whereHas('property', fn (Builder $p) => $p->where('website_id', $websiteId));
            })
            ->orderByDesc('last_checked_at')
            ->orderByDesc('id')
            ->get();

        return response()->streamDownload(function () use ($urls): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'Website',
                'URL',
                'Sumber',
                'Status Indexing',
                'Metode Cek',
                'HTTP Status',
                'Indexable',
                'Robots Allowed',
                'Noindex',
                'Canonical URL',
                'Coverage State (GSC)',
                'Alasan Pemblokiran',
                'Rekomendasi Perbaikan',
                'Terakhir Dicek (WIB)',
            ]);

            foreach ($urls as $url) {
                $latest = $url->latestCheck;
                fputcsv($handle, [
                    $url->property?->website?->name ?? $url->property?->name ?? '-',
                    $url->url,
                    $url->source,
                    $url->index_status,
                    $latest?->method_used ?? '-',
                    $url->http_status ?? 'N/A',
                    $url->is_indexable ? 'Ya' : 'Tidak',
                    $latest ? ($latest->robots_allowed ? 'Diizinkan' : 'Diblokir') : '-',
                    $latest ? ($latest->has_noindex ? 'Ya' : 'Tidak') : '-',
                    $url->canonical_url ?? '-',
                    $url->coverage_state ?? '-',
                    $url->blocking_reason ?? '-',
                    $latest?->recommended_action ?? '-',
                    $url->last_checked_at?->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s') ?? '-',
                ]);
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function checkDefacement(Request $request, Website $website): JsonResponse|RedirectResponse
    {
        $result = $this->websiteMonitorService->scanSemanticDefacement($website);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        if (! $result['success']) {
            return back()->with('error', $result['message']);
        }

        return back()->with($result['is_suspicious'] ? 'error' : 'success', $result['message']);
    }

    public function toggleMaintenance(Website $website): RedirectResponse
    {
        $nextState = ! (bool) $website->is_maintenance;
        $website->update(['is_maintenance' => $nextState]);

        return back()->with(
            'success',
            $nextState
                ? 'Mode Maintenance diaktifkan untuk "'.$website->name.'" (alert WhatsApp dibungkam sementara).'
                : 'Mode Maintenance dinonaktifkan untuk "'.$website->name.'".'
        );
    }

    public function checkAll(Request $request): RedirectResponse
    {
        $websiteIds = Website::query()->active()->orderBy('id')->pluck('id');
        foreach ($websiteIds as $websiteId) {
            RunMonitoringCheckJob::dispatch('website', (int) $websiteId);
        }

        $vpsCheckedCount = 0;
        if ($request->boolean('include_vps')) {
            $vpsIds = VpsServer::query()->active()->orderBy('id')->pluck('id');
            foreach ($vpsIds as $vpsId) {
                RunMonitoringCheckJob::dispatch('vps', (int) $vpsId);
            }
            $vpsCheckedCount = $vpsIds->count();
        }

        return back()->with(
            'success',
            sprintf(
                'Pengecekan massal dijadwalkan di antrean (%d website%s).',
                $websiteIds->count(),
                $request->boolean('include_vps') ? ' dan '.$vpsCheckedCount.' server VPS' : ''
            )
        );
    }

    /**
     * Create or update linked SeoProperty and ensure primary URL is registered in seo_urls.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function syncWebsiteSeoProperty(Website $website, StoreWebsiteRequest $request, array $validated): SeoProperty
    {
        $existing = SeoProperty::query()->where('website_id', $website->id)->first();
        $jsonInput = $request->resolveServiceAccountJsonInput();
        $clearJson = $request->boolean('clear_gsc_json');

        $rawWebsiteUrl = trim((string) $website->url);
        $contentHomeUrl = MonitorHttp::deriveContentHomepageUrl($rawWebsiteUrl);
        $newBaseUrl = rtrim($contentHomeUrl, '/');
        $baseUrlChanged = $existing && rtrim((string) $existing->base_url, '/') !== $newBaseUrl;
        $inferredSitemap = MonitorHttp::isXmlSitemapUrl($rawWebsiteUrl) ? $rawWebsiteUrl : null;
        $resolvedSitemapUrl = $baseUrlChanged
            ? $inferredSitemap
            : ($validated['sitemap_url'] ?? $existing?->sitemap_url ?? $inferredSitemap);

        $resolvedGscSiteUrl = trim((string) ($validated['gsc_site_url'] ?? ''));
        if ($resolvedGscSiteUrl === '' && ! $baseUrlChanged) {
            $resolvedGscSiteUrl = trim((string) ($existing?->gsc_site_url ?? ''));
        }

        $propertyData = [
            'website_id' => $website->id,
            'name' => $website->name,
            'base_url' => $newBaseUrl,
            'gsc_site_url' => $resolvedGscSiteUrl !== '' ? $resolvedGscSiteUrl : null,
            'sitemap_url' => $resolvedSitemapUrl,
            'preferred_method' => $validated['preferred_method'] ?? $existing?->preferred_method ?? 'auto',
            'is_active' => (bool) $website->is_active,
            'monitor_cwv' => $request->has('monitor_cwv') ? $request->boolean('monitor_cwv') : (bool) ($existing?->monitor_cwv ?? false),
            'check_interval_minutes' => max(60, (int) $website->check_interval_minutes),
        ];

        if ($baseUrlChanged) {
            $propertyData['sitemap_urls'] = $inferredSitemap ? [$inferredSitemap] : null;
        }

        if ($clearJson) {
            $propertyData['gsc_service_account_json'] = null;
        } elseif ($jsonInput !== null) {
            $propertyData['gsc_service_account_json'] = $jsonInput;
        }

        if ($existing) {
            $existing->update($propertyData);
            $property = $existing->fresh();
        } else {
            $property = SeoProperty::query()->create($propertyData);
        }

        $this->seoUrlDiscoveryService->purgeXmlRowsFromProperty($property);

        $normalizedUrl = SeoUrl::normalizeStoredUrl($contentHomeUrl);
        if (! MonitorHttp::isXmlSitemapUrl($normalizedUrl)) {
            SeoUrl::query()->firstOrCreate(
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
        }

        return $property;
    }

    protected function ensureSeoPropertyForWebsite(Website $website): SeoProperty
    {
        $rawWebsiteUrl = trim((string) $website->url);
        $contentHomeUrl = MonitorHttp::deriveContentHomepageUrl($rawWebsiteUrl);
        $inferredSitemap = MonitorHttp::isXmlSitemapUrl($rawWebsiteUrl) ? $rawWebsiteUrl : null;

        $property = SeoProperty::query()->firstOrCreate(
            ['website_id' => $website->id],
            [
                'name' => $website->name,
                'base_url' => rtrim($contentHomeUrl, '/'),
                'sitemap_url' => $inferredSitemap,
                'preferred_method' => 'auto',
                'is_active' => true,
                'check_interval_minutes' => max(60, (int) $website->check_interval_minutes),
            ]
        );

        if ($inferredSitemap !== null && empty($property->sitemap_url)) {
            $property->update([
                'sitemap_url' => $inferredSitemap,
                'base_url' => rtrim($contentHomeUrl, '/'),
            ]);
            $property = $property->fresh();
        }

        $normalizedUrl = SeoUrl::normalizeStoredUrl($contentHomeUrl);
        if (! MonitorHttp::isXmlSitemapUrl($normalizedUrl)) {
            SeoUrl::query()->firstOrCreate(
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
        }

        return $property;
    }

    /**
     * Build structured 4-tab technical SEO, AI Crawlers, GSC Trends, & Core Web Vitals payload
     * for the unified Websites drawer.
     *
     * @return array<string, mixed>|null
     */
    protected function buildSeoDetailPayload(Website $website, ?SeoUrl $preloadedMainUrl = null, ?Collection $preloadedSampleUrls = null): ?array
    {
        if ($website->check_category !== 'live_and_indexing') {
            return null;
        }

        $property = $website->seoProperty;
        $urls = $preloadedSampleUrls ?? ($property?->urls ?? collect());
        if ($preloadedMainUrl !== null) {
            $mainUrl = $preloadedMainUrl;
        } else {
            $normalizedMain = SeoUrl::normalizeStoredUrl($website->url);
            $mainUrl = $urls->firstWhere('url', $normalizedMain) ?? $urls->first();
        }
        $latest = $mainUrl?->latestCheck;
        $rawMeta = is_array($latest?->raw_meta) ? $latest->raw_meta : [];
        $auditMeta = is_array($rawMeta['audit'] ?? null) ? $rawMeta['audit'] : [];
        $gscMeta = is_array($rawMeta['gsc'] ?? null) ? $rawMeta['gsc'] : [];
        $serpMeta = is_array($rawMeta['serp'] ?? null) ? $rawMeta['serp'] : [];

        // Robots.txt & AI Crawlers Matrix
        $robotsSnapshot = $property && is_array($property->robots_txt_snapshot) ? $property->robots_txt_snapshot : [];
        $botsRaw = is_array($robotsSnapshot['bots'] ?? null) ? $robotsSnapshot['bots'] : [];
        $searchBots = [];
        $aiBots = [];
        foreach ($botsRaw as $botName => $botInfo) {
            $entry = [
                'name' => (string) $botName,
                'status' => (string) ($botInfo['status'] ?? 'unspecified'),
                'detail' => $botInfo['detail'] ?? null,
            ];
            if (($botInfo['group'] ?? '') === 'search') {
                $searchBots[] = $entry;
            } else {
                $aiBots[] = $entry;
            }
        }

        // GSC 28-Day Search Analytics Series
        $metrics = $property
            ? $property->gscDailyMetrics->sortBy('metric_date')->values()->take(-28)
            : collect();
        $totalClicks = (int) $metrics->sum('clicks');
        $totalImpressions = (int) $metrics->sum('impressions');
        $avgCtrPct = $totalImpressions > 0 ? round(($totalClicks / $totalImpressions) * 100, 2) : 0.0;
        $avgPosition = $metrics->isNotEmpty() ? round((float) $metrics->avg('position'), 1) : 0.0;

        // Core Web Vitals (Mobile & Desktop)
        $cwvCollection = $property ? $property->cwvChecks->sortByDesc('checked_at') : collect();
        $formatCwv = static function (?SeoCwvCheck $row): ?array {
            if (! $row) {
                return null;
            }

            return [
                'strategy' => $row->strategy,
                'performance_score' => $row->performance_score,
                'overall_status' => $row->overall_status,
                'lcp_sec' => $row->lcp_ms !== null ? round($row->lcp_ms / 1000, 2) : null,
                'lcp_ms' => $row->lcp_ms,
                'inp_ms' => $row->inp_ms,
                'cls_score' => $row->cls_score,
                'fcp_sec' => $row->fcp_ms !== null ? round($row->fcp_ms / 1000, 2) : null,
                'ttfb_ms' => $row->ttfb_ms,
                'data_source' => $row->data_source,
                'error' => is_array($row->raw_metrics) ? ($row->raw_metrics['error'] ?? null) : null,
                'checked_at' => MonitorFormat::drawerTimestamp($row->checked_at),
            ];
        };

        $latestMobileCwv = $formatCwv($cwvCollection->where('strategy', 'mobile')->first());
        $latestDesktopCwv = $formatCwv($cwvCollection->where('strategy', 'desktop')->first());
        $cwvHistory = $cwvCollection->take(6)->map($formatCwv)->values()->all();

        return [
            'website_id' => $website->id,
            'target_url' => $website->url,
            'index_status' => $mainUrl?->index_status ?? $website->google_index_status ?? 'pending',
            'method_used' => $latest?->method_used ?? 'technical_only',
            'http_status' => $mainUrl?->http_status ?? $website->http_status,
            'final_url' => $auditMeta['final_url'] ?? $website->url,
            'is_redirected' => (bool) ($auditMeta['is_redirected'] ?? false),
            'redirect_hops' => (int) ($auditMeta['redirect_hops'] ?? 0),
            'redirect_chain' => $auditMeta['redirect_chain'] ?? ($mainUrl?->redirect_chain ?? []),
            'meta_robots' => $website->meta_robots ?? 'index, follow',
            'header_robots' => $auditMeta['header_robots'] ?? $mainUrl?->header_robots,
            'has_nofollow' => (bool) ($auditMeta['has_nofollow'] ?? false),
            'has_noarchive' => (bool) ($auditMeta['has_noarchive'] ?? false),
            'has_nosnippet' => (bool) ($auditMeta['has_nosnippet'] ?? false),
            'noindex_source' => $auditMeta['noindex_source'] ?? null,
            'robots_allowed' => $latest ? (bool) $latest->robots_allowed : $website->robots_txt_allowed,
            'robots_rule_detail' => $auditMeta['robots_rule_detail'] ?? null,
            'html_canonical' => $auditMeta['html_canonical_url'] ?? $mainUrl?->canonical_url ?? $website->canonical_url,
            'http_canonical' => $auditMeta['http_canonical_url'] ?? $mainUrl?->http_canonical_url,
            'canonical_status' => $auditMeta['canonical_status'] ?? $latest?->canonical_status ?? $website->canonical_status ?? 'pending',
            'google_canonical' => $gscMeta['google_canonical'] ?? null,
            'user_canonical' => $gscMeta['user_canonical'] ?? null,
            'title' => $auditMeta['title'] ?? $mainUrl?->meta_title,
            'title_length' => (int) ($auditMeta['title_length'] ?? $mainUrl?->title_length ?? 0),
            'meta_description' => $auditMeta['meta_description'] ?? $mainUrl?->meta_description,
            'description_length' => (int) ($auditMeta['description_length'] ?? $mainUrl?->description_length ?? 0),
            'has_meta_description' => $auditMeta['has_meta_description'] ?? (! empty($mainUrl?->meta_description)),
            'coverage_state' => $mainUrl?->coverage_state ?? ($gscMeta['coverage_state'] ?? null),
            'verdict' => $mainUrl?->last_verdict ?? ($gscMeta['verdict'] ?? null),
            'last_crawl_time' => $mainUrl?->last_crawl_time
                ? MonitorFormat::drawerTimestamp($mainUrl->last_crawl_time)
                : (! empty($gscMeta['last_crawl_time']) ? MonitorFormat::drawerTimestamp($gscMeta['last_crawl_time']) : null),
            'diagnosis_summary' => $latest?->diagnosis_summary,
            'recommended_action' => $latest?->recommended_action,
            'serp_provider' => $serpMeta['provider'] ?? null,
            'gsc_site_url' => $property?->gsc_site_url,
            'has_gsc_credentials' => $property ? $property->hasGscCredentials() : false,
            'gsc_quota_used' => $property ? (int) $property->daily_gsc_quota_used : 0,
            'gsc_quota_limit' => SeoProperty::DAILY_GSC_QUOTA_LIMIT,
            'sitemap_url' => $property?->sitemap_url,
            'sitemap_urls' => $urls->take(10)->map(fn (SeoUrl $u): array => [
                'id' => $u->id,
                'url' => $u->url,
                'index_status' => $u->index_status,
                'http_status' => $u->http_status,
                'source' => $u->source,
                'lastmod' => $u->sitemap_lastmod,
                'priority' => $u->sitemap_priority,
                'removed' => (bool) $u->is_removed_from_sitemap,
                'check_url' => route('websites.seo-urls.check', [$website->id, $u->id]),
            ])->values()->all(),
            'total_urls_count' => $property?->urls_count !== null ? (int) $property->urls_count : $urls->count(),
            'test_gsc_url' => route('websites.test-gsc', $website->id),
            'sync_sitemap_url' => route('websites.sync-sitemap', $website->id),
            'export_seo_url' => route('websites.seo-export', ['website_id' => $website->id]),
            'robots_ai' => [
                'robots_url' => $robotsSnapshot['robots_url'] ?? (rtrim($website->url, '/').'/robots.txt'),
                'robots_http_status' => $robotsSnapshot['robots_http_status'] ?? null,
                'has_llms_txt' => $robotsSnapshot['has_llms_txt'] ?? null,
                'llms_txt_status' => $robotsSnapshot['llms_txt_status'] ?? null,
                'llms_txt_url' => $robotsSnapshot['llms_txt_url'] ?? (rtrim($website->url, '/').'/llms.txt'),
                'llms_txt_excerpt' => $robotsSnapshot['llms_txt_excerpt'] ?? null,
                'robots_checked_at' => $property?->robots_checked_at ? MonitorFormat::drawerTimestamp($property->robots_checked_at) : null,
                'search_bots' => $searchBots,
                'ai_bots' => $aiBots,
            ],
            'gsc_trends' => [
                'sync_gsc_url' => route('websites.sync-gsc-trends', $website->id),
                'last_gsc_synced_at' => $property?->last_gsc_synced_at ? MonitorFormat::drawerTimestamp($property->last_gsc_synced_at) : null,
                'totals' => [
                    'clicks' => $totalClicks,
                    'impressions' => $totalImpressions,
                    'ctr_pct' => $avgCtrPct,
                    'avg_position' => $avgPosition,
                    'days_count' => $metrics->count(),
                ],
                'series' => $metrics->map(fn ($m): array => [
                    'date' => $m->metric_date->format('Y-m-d'),
                    'label' => $m->metric_date->format('d/m'),
                    'clicks' => (int) $m->clicks,
                    'impressions' => (int) $m->impressions,
                    'ctr_pct' => round($m->ctr * 100, 2),
                    'position' => round($m->position, 1),
                ])->values()->all(),
            ],
            'cwv' => [
                'monitor_cwv' => (bool) ($property?->monitor_cwv ?? false),
                'pagespeed_configured' => $this->cwvService->isApiKeyConfigured(),
                'check_cwv_url' => route('websites.check-cwv', $website->id),
                'last_cwv_checked_at' => $property?->last_cwv_checked_at ? MonitorFormat::drawerTimestamp($property->last_cwv_checked_at) : null,
                'mobile' => $latestMobileCwv,
                'desktop' => $latestDesktopCwv,
                'history' => $cwvHistory,
            ],
        ];
    }

    /**
     * @return array{0: array<string, int>, 1: array<int, int>}
     */
    protected function buildSeoUrlsSummary(int $propertyId): array
    {
        $baseQuery = SeoUrl::query()->where('seo_property_id', $propertyId);

        $newlyIndexedIds = SeoUrl::query()
            ->where('seo_property_id', $propertyId)
            ->where('index_status', 'indexed')
            ->whereHas('checks', fn (Builder $cq) => $cq->whereIn('index_status', ['not_indexed_yet', 'deindexed']))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return [[
            'total' => (clone $baseQuery)->count(),
            'indexed' => (clone $baseQuery)->where('index_status', 'indexed')->count(),
            'newly_indexed' => count($newlyIndexedIds),
            'indexable' => (clone $baseQuery)->where('index_status', 'indexable')->count(),
            'not_indexed_yet' => (clone $baseQuery)->where('index_status', 'not_indexed_yet')->count(),
            'blocked_technical' => (clone $baseQuery)->where('index_status', 'blocked_technical')->count(),
            'deindexed' => (clone $baseQuery)->where('index_status', 'deindexed')->count(),
            'pending' => (clone $baseQuery)->where('index_status', 'pending')->count(),
        ], $newlyIndexedIds];
    }

    /**
     * Format a discovered/monitored SeoUrl row for lazy-loaded popup rendering.
     *
     * @return array<string, mixed>
     */
    protected function formatSeoUrlItem(Website $website, SeoUrl $seoUrl, bool $isNewlyIndexed = false): array
    {
        $latestCheck = $seoUrl->latestCheck;
        $parts = parse_url((string) $seoUrl->url);
        $path = is_array($parts) && ! empty($parts['path']) ? $parts['path'] : '/';
        if (is_array($parts) && ! empty($parts['query'])) {
            $path .= '?'.$parts['query'];
        }

        $httpStatus = $seoUrl->http_status;
        $isPrivateHttp = in_array($httpStatus, [401, 403], true);

        [$statusLabel, $statusTone] = match ($seoUrl->index_status) {
            'indexed' => ['Terindeks GSC', 'tone-ok'],
            'indexable' => ['Indexable (Teknis OK)', 'tone-ok'],
            'not_indexed_yet' => ['Belum Terindeks', 'tone-warn'],
            'blocked_technical' => [$isPrivateHttp ? 'Web Pribadi (HTTP '.$httpStatus.')' : 'Diblokir Teknis / Pribadi', 'tone-danger'],
            'deindexed' => ['De-indexed', 'tone-danger'],
            default => ['Menunggu Cek', 'tone-neutral'],
        };

        $sourceLabel = match ($seoUrl->source) {
            'sitemap' => 'Sitemap',
            'wp_api' => 'WP REST API',
            'crawler' => 'Crawler',
            default => 'Manual',
        };

        $hints = [];
        if ($isPrivateHttp) {
            $hints[] = 'HTTP '.$httpStatus.' (Memerlukan Login / Dibatasi)';
        } elseif ($httpStatus !== null && $httpStatus !== 200) {
            $hints[] = 'HTTP '.$httpStatus;
        }
        if ($latestCheck?->has_noindex) {
            $hints[] = 'Tag Noindex';
        }
        if ($latestCheck && $latestCheck->robots_allowed === false) {
            $hints[] = 'robots.txt Disallow';
        }
        if (! empty($seoUrl->blocking_reason)) {
            $hints[] = $seoUrl->blocking_reason;
        } elseif ($seoUrl->index_status === 'indexable') {
            $hints[] = 'Hubungkan GSC untuk status live Google';
        } elseif (! empty($seoUrl->coverage_state)) {
            $hints[] = $seoUrl->coverage_state;
        }

        return [
            'id' => $seoUrl->id,
            'url' => $seoUrl->url,
            'path' => $path,
            'source' => $seoUrl->source,
            'source_label' => $sourceLabel,
            'index_status' => $seoUrl->index_status,
            'is_newly_indexed' => $isNewlyIndexed,
            'coverage_state' => $seoUrl->coverage_state,
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'detail_hint' => count($hints) > 0 ? implode(' • ', array_slice(array_unique($hints), 0, 2)) : null,
            'http_status' => $httpStatus,
            'method_used' => $latestCheck?->method_used,
            'formatted_last_checked' => $seoUrl->last_checked_at
                ? MonitorFormat::drawerTimestamp($seoUrl->last_checked_at)
                : 'Belum dicek',
            'check_url' => route('websites.seo-urls.check', [$website->id, $seoUrl->id]),
        ];
    }
}
