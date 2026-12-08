<?php

namespace App\Http\Controllers;

use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\VpsServerResource;
use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Support\MonitorFormat;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;

class DashboardController extends Controller
{
    public function index(): View
    {
        $websites = Website::query()->get();
        $totalWebsites = $websites->count();

        $problemWebsites = $websites->filter(fn (Website $w): bool => $w->isProblematic())->count();
        $onlineWebsites = $websites->filter(
            fn (Website $w): bool => $w->live_status === 'online' && ! $w->isProblematic()
        )->count();
        $redirectWebsites = $websites->where('live_status', 'redirect')->count();
        $downWebsites = $websites->where('live_status', 'down')->count();
        $loginFailedWebsites = $websites->filter(
            fn (Website $w): bool => $w->check_category === 'live_and_system' && $w->login_status === 'failed'
        )->count();
        $pendingWebsites = $websites->where('live_status', 'pending')->count();

        $onlinePercentage = $totalWebsites > 0
            ? round(($onlineWebsites / $totalWebsites) * 100, 1)
            : 0.0;

        $vpsModels = VpsServer::query()->orderBy('id')->get();
        $totalVps = $vpsModels->count();
        $healthyVps = $vpsModels->where('status', 'aman')->count();
        $warningVps = $vpsModels->whereIn('status', ['warning', 'penuh'])->count();
        $criticalVps = $vpsModels->where('status', 'penuh')->count();
        $pendingVps = $vpsModels->where('status', 'pending')->count();

        $latestWebsiteCheck = Website::query()->max('last_checked_at');
        $latestVpsCheck = VpsServer::query()->max('last_checked_at');
        $lastCheckedAt = collect([$latestWebsiteCheck, $latestVpsCheck])
            ->filter()
            ->map(fn ($dt): Carbon => Carbon::parse($dt))
            ->sortDesc()
            ->first();

        $latestLogModels = ErrorLog::query()
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get();

        $since24h = now()->subDay();
        $totalChecks24h = MonitoringLog::query()->where('checked_at', '>=', $since24h)->count();
        $healthyChecks24h = MonitoringLog::query()
            ->where('checked_at', '>=', $since24h)
            ->where('is_healthy', true)
            ->count();

        $kpis = [
            'total_websites' => $totalWebsites,
            'online_websites' => $onlineWebsites,
            'online_percentage' => $onlinePercentage,
            'problem_websites' => $problemWebsites,
            'redirect_websites' => $redirectWebsites,
            'down_websites' => $downWebsites,
            'login_failed_websites' => $loginFailedWebsites,
            'pending_websites' => $pendingWebsites,
            'total_vps' => $totalVps,
            'healthy_vps' => $healthyVps,
            'warning_vps' => $warningVps,
            'critical_vps' => $criticalVps,
            'pending_vps' => $pendingVps,
            'unresolved_logs' => ErrorLog::query()->where('status', 'unresolved')->count(),
            'total_checks_24h' => $totalChecks24h,
            'uptime_percentage_24h' => $totalChecks24h > 0
                ? round(($healthyChecks24h / $totalChecks24h) * 100, 1)
                : 0.0,
        ];

        $vpsServers = VpsServerResource::collection($vpsModels)->resolve();
        $latestLogs = ErrorLogResource::collection($latestLogModels)->resolve();

        return view('dashboard.index', compact('kpis', 'lastCheckedAt', 'vpsServers', 'latestLogs'));
    }

    public function status(): JsonResponse
    {
        $this->triggerDueChecksIfSchedulerIdle();

        $websites = Website::query()->get();
        $totalWebsites = $websites->count();
        $problemWebsites = $websites->filter(fn (Website $w): bool => $w->isProblematic())->count();
        $onlineWebsites = $websites->filter(
            fn (Website $w): bool => $w->live_status === 'online' && ! $w->isProblematic()
        )->count();

        $vpsModels = VpsServer::query()->get();
        $totalVps = $vpsModels->count();
        $warningVps = $vpsModels->whereIn('status', ['warning', 'penuh'])->count();

        $latestWebsiteCheck = $websites->max('last_checked_at');
        $latestVpsCheck = $vpsModels->max('last_checked_at');
        $lastCheckedAt = collect([$latestWebsiteCheck, $latestVpsCheck])
            ->filter()
            ->map(fn ($dt): Carbon => Carbon::parse($dt))
            ->sortDesc()
            ->first();

        $parts = [];
        if ($totalWebsites > 0) {
            $parts[] = sprintf('%d/%d Website Online', $onlineWebsites, $totalWebsites);
            if ($problemWebsites > 0) {
                $parts[] = sprintf('%d Bermasalah', $problemWebsites);
            }
        }
        if ($totalVps > 0) {
            $parts[] = $warningVps > 0
                ? sprintf('%d VPS Warning/Penuh', $warningVps)
                : sprintf('%d VPS Aman', $totalVps);
        }

        return response()->json([
            'last_checked_at' => $lastCheckedAt?->toIso8601String(),
            'last_checked_wib' => MonitorFormat::timeWib($lastCheckedAt, true),
            'total_websites' => $totalWebsites,
            'online_websites' => $onlineWebsites,
            'problem_websites' => $problemWebsites,
            'total_vps' => $totalVps,
            'warning_vps' => $warningVps,
            'unresolved_logs' => ErrorLog::query()->where('status', 'unresolved')->count(),
            'has_problem' => $problemWebsites > 0 || $warningVps > 0,
            'status_summary' => count($parts) > 0 ? implode(', ', $parts) : 'Belum ada target aktif',
        ]);
    }

    protected function triggerDueChecksIfSchedulerIdle(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $lastSchedulerRun = (int) Cache::get('monitor:scheduler_last_run', 0);
        if ($lastSchedulerRun > 0 && (now()->timestamp - $lastSchedulerRun) < 90) {
            return;
        }

        $now = now();
        $hasDueWebsite = Website::query()->active()->get()->contains(
            fn (Website $website): bool => $website->isDueForCheck($now)
        );
        $hasDueVps = ! $hasDueWebsite && VpsServer::query()->active()->get()->contains(
            fn (VpsServer $vps): bool => $vps->isDueForCheck($now)
        );

        if (! $hasDueWebsite && ! $hasDueVps) {
            return;
        }

        $lock = Cache::lock('monitor:web_fallback_lock', 55);
        if (! $lock->get()) {
            return;
        }

        $phpBinary = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $artisanPath = base_path('artisan');

        if (DIRECTORY_SEPARATOR === '\\') {
            $cmd = sprintf('start /B "" %s %s monitor:run > NUL 2>&1', escapeshellarg($phpBinary), escapeshellarg($artisanPath));
            @pclose(@popen($cmd, 'r'));
        } else {
            $cmd = sprintf('%s %s monitor:run > /dev/null 2>&1 &', escapeshellarg($phpBinary), escapeshellarg($artisanPath));
            @exec($cmd);
        }
    }
}
