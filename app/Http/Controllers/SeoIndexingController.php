<?php

namespace App\Http\Controllers;

use App\Jobs\RunMonitoringCheckJob;
use App\Models\Website;
use App\Services\SeoIndexingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class SeoIndexingController extends Controller
{
    public function __construct(
        protected SeoIndexingService $seoIndexingService
    ) {}

    public function index(): View
    {
        $websites = Website::query()
            ->orderByDesc('seo_checked_at')
            ->orderByDesc('id')
            ->get();

        $meta = [
            'total' => $websites->count(),
            'healthy' => $websites->filter(function (Website $w): bool {
                return $w->seo_checked_at !== null
                    && $w->robots_txt_allowed !== false
                    && ! str_contains(strtolower((string) $w->meta_robots), 'noindex')
                    && $w->google_index_status !== 'deindexed';
            })->count(),
            'blocked' => $websites->filter(function (Website $w): bool {
                return $w->robots_txt_allowed === false
                    || str_contains(strtolower((string) $w->meta_robots), 'noindex')
                    || $w->canonical_status === 'mismatch';
            })->count(),
            'deindexed' => $websites->where('google_index_status', 'deindexed')->count(),
            'google_api_configured' => $this->seoIndexingService->isGoogleApiConfigured(),
        ];

        return view('seo.index', compact('websites', 'meta'));
    }

    public function check(Website $website): RedirectResponse
    {
        $checked = $this->seoIndexingService->checkWebsite($website);

        return back()->with('success', 'Audit SEO & Live Indexing untuk "'.$checked->name.'" selesai.');
    }

    public function checkAll(): RedirectResponse
    {
        $websiteIds = Website::query()->active()->orderBy('id')->pluck('id');
        foreach ($websiteIds as $id) {
            RunMonitoringCheckJob::dispatch('seo', (int) $id);
        }

        return back()->with('success', sprintf('Audit SEO & Live Indexing dijadwalkan untuk %d website aktif.', $websiteIds->count()));
    }
}
