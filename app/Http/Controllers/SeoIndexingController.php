<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSeoPropertyRequest;
use App\Http\Requests\StoreSeoUrlsRequest;
use App\Http\Requests\UpdateSeoPropertyRequest;
use App\Http\Resources\SeoUrlResource;
use App\Models\ErrorLog;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Services\AiDiagnosisService;
use App\Services\GoogleSearchConsoleService;
use App\Services\SeoIndexingService;
use App\Services\SerperSearchService;
use App\Support\MonitorFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SeoIndexingController extends Controller
{
    public function __construct(
        protected SeoIndexingService $seoIndexingService,
        protected GoogleSearchConsoleService $gscService,
        protected SerperSearchService $serperService
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');
        $propertyFilter = (string) $request->query('property', 'all');

        $allowedStatuses = ['all', 'indexed', 'not_indexed_yet', 'blocked_technical', 'deindexed', 'pending'];
        if (! in_array($status, $allowedStatuses, true)) {
            $status = 'all';
        }

        $propertyModels = SeoProperty::query()
            ->with('website:id,name,url')
            ->withCount('urls')
            ->orderBy('id')
            ->get();

        $properties = $propertyModels->map(function (SeoProperty $prop): array {
            $clientEmail = null;
            if (! empty($prop->gsc_service_account_json)) {
                try {
                    $parsed = $this->gscService->parseServiceAccountJson((string) $prop->gsc_service_account_json);
                    $clientEmail = $parsed['client_email'];
                } catch (Throwable) {
                    $clientEmail = null;
                }
            }

            return [
                'id' => $prop->id,
                'website_id' => $prop->website_id,
                'website_name' => $prop->website?->name,
                'name' => $prop->name,
                'base_url' => $prop->base_url,
                'gsc_site_url' => $prop->gsc_site_url,
                'sitemap_url' => $prop->sitemap_url,
                'preferred_method' => $prop->preferred_method,
                'is_active' => (bool) $prop->is_active,
                'check_interval_minutes' => (int) $prop->check_interval_minutes,
                'has_gsc_credentials' => $prop->hasGscCredentials(),
                'gsc_client_email' => $clientEmail,
                'remaining_gsc_quota' => $prop->remainingDailyGscQuota(),
                'daily_gsc_quota_used' => (int) $prop->daily_gsc_quota_used,
                'urls_count' => (int) $prop->urls_count,
                'last_synced_at_human' => $prop->last_synced_at
                    ? MonitorFormat::logTimestamp($prop->last_synced_at)
                    : 'Belum disinkronkan',
            ];
        })->values()->all();

        $selectedPropertyId = $propertyFilter !== 'all' && ctype_digit($propertyFilter)
            ? (int) $propertyFilter
            : null;

        $kpiBaseQuery = SeoUrl::query()
            ->when($selectedPropertyId !== null, fn ($q) => $q->where('seo_property_id', $selectedPropertyId));

        $kpi = [
            'total' => (clone $kpiBaseQuery)->count(),
            'indexed' => (clone $kpiBaseQuery)->where('index_status', 'indexed')->count(),
            'not_indexed_yet' => (clone $kpiBaseQuery)->where('index_status', 'not_indexed_yet')->count(),
            'blocked_technical' => (clone $kpiBaseQuery)->where('index_status', 'blocked_technical')->count(),
            'deindexed' => (clone $kpiBaseQuery)->where('index_status', 'deindexed')->count(),
            'pending' => (clone $kpiBaseQuery)->where('index_status', 'pending')->count(),
        ];

        $urlsQuery = SeoUrl::query()
            ->with(['property:id,name,base_url', 'latestCheck'])
            ->when($selectedPropertyId !== null, fn ($q) => $q->where('seo_property_id', $selectedPropertyId))
            ->when($status !== 'all', fn ($q) => $q->where('index_status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $term = '%'.$search.'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->whereLike('url', $term, caseSensitive: false)
                        ->orWhereLike('coverage_state', $term, caseSensitive: false)
                        ->orWhereLike('blocking_reason', $term, caseSensitive: false);
                });
            })
            ->orderByRaw("CASE index_status WHEN 'deindexed' THEN 0 WHEN 'blocked_technical' THEN 1 WHEN 'not_indexed_yet' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END ASC")
            ->orderByDesc('last_checked_at')
            ->orderByDesc('id');

        $paginator = $urlsQuery->paginate(25)->withQueryString();
        $urlItems = SeoUrlResource::collection($paginator->getCollection())->resolve($request);

        $websites = Website::query()->orderBy('name')->get(['id', 'name', 'url']);
        $serpConfig = [
            'configured' => $this->serperService->isConfigured(),
            'provider' => $this->serperService->activeProvider(),
        ];
        $filters = [
            'search' => $search,
            'status' => $status,
            'property' => $selectedPropertyId !== null ? (string) $selectedPropertyId : 'all',
        ];

        return view('seo.index', compact(
            'properties',
            'kpi',
            'paginator',
            'urlItems',
            'websites',
            'serpConfig',
            'filters'
        ));
    }

    public function storeProperty(StoreSeoPropertyRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $property = SeoProperty::query()->create([
            'website_id' => $validated['website_id'] ?? null,
            'name' => $validated['name'],
            'base_url' => rtrim((string) $validated['base_url'], '/'),
            'gsc_site_url' => $validated['gsc_site_url'] ?? null,
            'sitemap_url' => $validated['sitemap_url'] ?? null,
            'preferred_method' => $validated['preferred_method'],
            'gsc_service_account_json' => $validated['gsc_service_account_json'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'check_interval_minutes' => (int) $validated['check_interval_minutes'],
        ]);

        return redirect()
            ->route('seo.index', ['property' => $property->id])
            ->with('success', sprintf('Properti SEO "%s" berhasil ditambahkan.', $property->name));
    }

    public function updateProperty(UpdateSeoPropertyRequest $request, SeoProperty $seoProperty): RedirectResponse
    {
        $validated = $request->validated();

        $payload = [
            'website_id' => $validated['website_id'] ?? null,
            'name' => $validated['name'],
            'base_url' => rtrim((string) $validated['base_url'], '/'),
            'gsc_site_url' => $validated['gsc_site_url'] ?? null,
            'sitemap_url' => $validated['sitemap_url'] ?? null,
            'preferred_method' => $validated['preferred_method'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'check_interval_minutes' => (int) $validated['check_interval_minutes'],
        ];

        if ($request->boolean('clear_gsc_json')) {
            $payload['gsc_service_account_json'] = null;
        } elseif (! empty($validated['gsc_service_account_json'])) {
            $payload['gsc_service_account_json'] = $validated['gsc_service_account_json'];
        }

        $seoProperty->update($payload);

        return back()->with('success', sprintf('Properti SEO "%s" berhasil diperbarui.', $seoProperty->name));
    }

    public function destroyProperty(SeoProperty $seoProperty): RedirectResponse
    {
        $name = $seoProperty->name;
        $seoProperty->delete();

        return redirect()
            ->route('seo.index')
            ->with('success', sprintf('Properti SEO "%s" beserta seluruh riwayat URL-nya telah dihapus.', $name));
    }

    public function testPropertyGsc(Request $request, SeoProperty $seoProperty): JsonResponse|RedirectResponse
    {
        $result = $this->gscService->verifyConnection($seoProperty);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function syncSitemap(SeoProperty $seoProperty): RedirectResponse
    {
        $result = $this->seoIndexingService->syncSitemap($seoProperty);

        if ($result['error'] !== null) {
            return back()->with('error', $result['error']);
        }

        return redirect()
            ->route('seo.index', ['property' => $seoProperty->id])
            ->with('success', sprintf(
                'Sinkronisasi sitemap selesai: %d URL ditemukan (%d baru ditambahkan, %d diperbarui).',
                $result['total_found'],
                $result['imported'],
                $result['updated']
            ));
    }

    public function storeUrls(StoreSeoUrlsRequest $request): RedirectResponse
    {
        $propertyId = (int) $request->validated('seo_property_id');
        $extracted = $request->extractValidUrls();

        if ($extracted['urls'] === []) {
            return back()->with('error', 'Tidak ditemukan URL HTTP/HTTPS yang valid pada input Anda.');
        }

        $inserted = 0;
        $skippedDuplicate = 0;

        foreach ($extracted['urls'] as $rawUrl) {
            $normalized = SeoUrl::normalizeStoredUrl($rawUrl);
            $hash = SeoUrl::makeUrlHash($normalized);

            $exists = SeoUrl::query()
                ->where('seo_property_id', $propertyId)
                ->where('url_hash', $hash)
                ->exists();

            if ($exists) {
                $skippedDuplicate++;

                continue;
            }

            SeoUrl::query()->create([
                'seo_property_id' => $propertyId,
                'url' => $normalized,
                'url_hash' => $hash,
                'source' => $extracted['source'],
                'index_status' => 'pending',
                'is_indexable' => true,
            ]);
            $inserted++;
        }

        return redirect()
            ->route('seo.index', ['property' => $propertyId])
            ->with('success', sprintf(
                'Impor URL selesai: %d URL baru disimpan, %d duplikat dilewati, %d baris tidak valid.',
                $inserted,
                $skippedDuplicate,
                $extracted['invalid_count']
            ));
    }

    public function checkUrl(SeoUrl $seoUrl): RedirectResponse
    {
        $check = $this->seoIndexingService->checkUrl($seoUrl);

        return back()->with('success', sprintf(
            'Pemeriksaan URL selesai (%s): %s.',
            strtoupper($check->index_status),
            $check->diagnosis_summary
        ));
    }

    public function checkProperty(SeoProperty $seoProperty): RedirectResponse
    {
        $stats = $this->seoIndexingService->checkProperty($seoProperty, 50);

        return back()->with('success', sprintf(
            'Pengecekan "%s" selesai: %d URL dicek (%d terindeks, %d belum terindeks, %d diblokir, %d de-indexed).',
            $seoProperty->name,
            $stats['checked'],
            $stats['indexed'],
            $stats['not_indexed_yet'],
            $stats['blocked'],
            $stats['deindexed']
        ));
    }

    public function checkAll(): RedirectResponse
    {
        $stats = $this->seoIndexingService->checkDue(force: true, limit: 50);

        return back()->with('success', sprintf(
            'Audit Live Indexing selesai: %d properti, %d URL dicek (%d terindeks, %d belum terindeks, %d diblokir, %d de-indexed).',
            $stats['properties_checked'],
            $stats['urls_checked'],
            $stats['indexed'],
            $stats['not_indexed_yet'],
            $stats['blocked'],
            $stats['deindexed']
        ));
    }

    public function check(Website $website): RedirectResponse
    {
        $checked = $this->seoIndexingService->checkWebsite($website);

        return back()->with('success', 'Audit SEO & Live Indexing untuk "'.$checked->name.'" selesai.');
    }

    public function analyze(
        Request $request,
        Website $website,
        AiDiagnosisService $aiDiagnosisService
    ): JsonResponse|RedirectResponse {
        $force = $request->boolean('force');

        $seoLog = ErrorLog::query()
            ->where('target_type', 'website')
            ->where('target_id', $website->id)
            ->whereIn('category', ['seo_deindexed', 'indexing_blocked'])
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('id')
            ->first();

        if ($seoLog) {
            $result = $aiDiagnosisService->analyzeIncident($seoLog, $force);
            $fresh = $seoLog->fresh();
            $payload = [
                'success' => $result['success'],
                'summary' => $fresh?->ai_summary,
                'analyzed_at' => $fresh?->ai_analyzed_at
                    ? MonitorFormat::drawerTimestamp($fresh->ai_analyzed_at)
                    : null,
                'message' => $result['message'],
            ];

            if ($request->expectsJson()) {
                return response()->json($payload, $result['success'] ? 200 : 422);
            }

            return back()->with($result['success'] ? 'success' : 'error', $result['message']);
        }

        if (! $aiDiagnosisService->isConfigured()) {
            $msg = 'AI_API_KEY belum dikonfigurasi pada environment.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $aiResult = $aiDiagnosisService->analyzeSeoCheck($website->url, [
            'http_status' => $website->http_status,
            'meta_robots' => $website->meta_robots,
            'robots_txt_allowed' => $website->robots_txt_allowed,
            'canonical_status' => $website->canonical_status,
            'canonical_url' => $website->canonical_url,
            'google_index_status' => $website->google_index_status,
            'seo_issues' => $website->seo_issues ?? [],
        ]);

        if (! is_array($aiResult)) {
            $msg = 'Gagal mendapatkan analisa SEO dari AI DeepSeek.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $lines = [];
        if (! empty($aiResult['summary'])) {
            $lines[] = 'Ringkasan AI:';
            $lines[] = $aiResult['summary'];
        }
        if (! empty($aiResult['issues'])) {
            $lines[] = '';
            $lines[] = 'Temuan & Langkah Perbaikan:';
            foreach ($aiResult['issues'] as $idx => $issue) {
                $lines[] = ($idx + 1).'. '.$issue;
            }
        }

        $summaryText = trim(implode("\n", $lines)) ?: 'Analisa SEO selesai: tidak ditemukan masalah krusial.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'summary' => $summaryText,
                'analyzed_at' => MonitorFormat::drawerTimestamp(now()),
                'message' => 'Analisa AI DeepSeek untuk SEO berhasil dibuat.',
            ]);
        }

        return back()->with('success', 'Analisa AI DeepSeek untuk SEO selesai.');
    }

    public function destroyUrl(SeoUrl $seoUrl): RedirectResponse
    {
        $urlText = $seoUrl->url;
        $seoUrl->delete();

        return back()->with('success', sprintf('URL "%s" dihapus dari pemantauan SEO.', $urlText));
    }

    public function testSerp(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'url'],
        ]);

        $result = $this->serperService->checkSiteIndex((string) $validated['url']);

        if ($request->expectsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422);
        }

        if (! $result['ok']) {
            return back()->with('error', $result['error'] ?: 'Uji SERP API gagal.');
        }

        $msg = $result['found']
            ? sprintf('Indikatif SERP (%s): URL ditemukan pada posisi #%s (%s).', strtoupper($result['provider']), (string) ($result['position'] ?? '?'), $result['query'])
            : sprintf('Indikatif SERP (%s): URL belum muncul pada %s (bukan verifikasi resmi GSC).', strtoupper($result['provider']), $result['query']);

        return back()->with('success', $msg);
    }

    public function export(Request $request): StreamedResponse
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');
        $propertyFilter = (string) $request->query('property', 'all');
        $selectedPropertyId = $propertyFilter !== 'all' && ctype_digit($propertyFilter)
            ? (int) $propertyFilter
            : null;

        $rows = SeoUrl::query()
            ->with(['property:id,name', 'latestCheck'])
            ->when($selectedPropertyId !== null, fn ($q) => $q->where('seo_property_id', $selectedPropertyId))
            ->when($status !== 'all', fn ($q) => $q->where('index_status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $term = '%'.$search.'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->whereLike('url', $term, caseSensitive: false)
                        ->orWhereLike('coverage_state', $term, caseSensitive: false)
                        ->orWhereLike('blocking_reason', $term, caseSensitive: false);
                });
            })
            ->orderByDesc('last_checked_at')
            ->orderBy('id')
            ->get();

        $filename = 'laporan-live-indexing-seo-'.now()->timezone('Asia/Jakarta')->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // UTF-8 BOM so Excel opens Indonesian characters cleanly
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Properti',
                'URL',
                'Sumber',
                'Status Index',
                'Metode Verifikasi',
                'Verdict',
                'Coverage State',
                'HTTP Status',
                'Indexable',
                'Robots Allowed',
                'Noindex',
                'Canonical Matches',
                'Canonical URL',
                'Di Sitemap',
                'Last Crawl Google',
                'Terakhir Dicek (WIB)',
                'Diagnosa Teknis',
                'Rekomendasi Tindakan',
            ]);

            foreach ($rows as $row) {
                $check = $row->latestCheck;
                fputcsv($out, [
                    $this->safeCsvCell((string) ($row->property?->name ?? '-')),
                    $this->safeCsvCell((string) $row->url),
                    (string) $row->source,
                    (string) $row->index_status,
                    (string) ($check?->method_used ?? 'pending'),
                    $this->safeCsvCell((string) ($row->last_verdict ?? '-')),
                    $this->safeCsvCell((string) ($row->coverage_state ?? '-')),
                    $row->http_status ?? '-',
                    $row->is_indexable ? 'Ya' : 'Tidak',
                    $check ? ($check->robots_allowed ? 'Ya' : 'Tidak') : '-',
                    $check ? ($check->has_noindex ? 'Ya' : 'Tidak') : '-',
                    $check ? ($check->canonical_matches ? 'Ya' : 'Tidak') : '-',
                    $this->safeCsvCell((string) ($row->canonical_url ?? '-')),
                    $row->in_sitemap ? 'Ya' : 'Tidak',
                    $row->last_crawl_time ? MonitorFormat::logTimestamp($row->last_crawl_time) : '-',
                    $row->last_checked_at ? MonitorFormat::logTimestamp($row->last_checked_at) : 'Belum dicek',
                    $this->safeCsvCell((string) ($check?->diagnosis_summary ?? '-')),
                    $this->safeCsvCell((string) ($check?->recommended_action ?? '-')),
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function safeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
