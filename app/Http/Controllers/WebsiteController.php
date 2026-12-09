<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWebsiteRequest;
use App\Http\Requests\UpdateWebsiteRequest;
use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\WebsiteResource;
use App\Jobs\RunMonitoringCheckJob;
use App\Models\ErrorLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Services\IncidentService;
use App\Services\VpsMonitorService;
use App\Services\WebsiteMonitorService;
use App\Support\MonitorFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WebsiteController extends Controller
{
    public function __construct(
        protected WebsiteMonitorService $websiteMonitorService,
        protected VpsMonitorService $vpsMonitorService,
        protected IncidentService $incidentService
    ) {}

    public function index(Request $request): View
    {
        $query = Website::query()->orderByDesc('created_at')->orderByDesc('id');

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

        $websiteModels = $query->get();
        $websites = WebsiteResource::collection($websiteModels)->resolve();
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

        $debugPayloads = [];
        foreach ($websites as $website) {
            $wid = $website['id'];
            if (isset($latestLogsByWebsite[$wid])) {
                $debugPayloads[$wid] = $latestLogsByWebsite[$wid];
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
                ];
            }
        }

        $filters = [
            'search' => $search,
            'category' => $category,
            'status' => $status,
        ];

        $meta = [
            'total' => Website::query()->count(),
            'filtered' => count($websites),
        ];

        return view('websites.index', compact('websites', 'debugPayloads', 'filters', 'meta'));
    }

    public function store(StoreWebsiteRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $isSystemCheck = $validated['check_category'] === 'live_and_system';
        $hasSecondaryCheck = in_array($validated['check_category'], ['live_and_system', 'live_and_indexing'], true);
        $techStack = ! empty($validated['tech_stack'])
            ? $validated['tech_stack']
            : $this->websiteMonitorService->detectTechStackForUrl($validated['url']);

        Website::query()->create([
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

        return redirect()->route('websites.index')->with('success', 'Target website berhasil ditambahkan.');
    }

    public function update(UpdateWebsiteRequest $request, Website $website): RedirectResponse
    {
        $validated = $request->validated();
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

        return redirect()->route('websites.index')->with('success', 'Konfigurasi target website berhasil diperbarui.');
    }

    public function destroy(Website $website): RedirectResponse
    {
        $name = $website->name;
        $this->incidentService->detachDeletedTarget('website', $website->id);
        $website->delete();

        return redirect()->route('websites.index')->with('success', 'Target website "'.$name.'" berhasil dihapus.');
    }

    public function check(Website $website): RedirectResponse
    {
        $checked = $this->websiteMonitorService->checkWebsite($website);

        return back()->with('success', 'Pengecekan website "'.$checked->name.'" selesai.');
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
}
