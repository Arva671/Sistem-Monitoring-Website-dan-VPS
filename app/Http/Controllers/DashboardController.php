<?php

namespace App\Http\Controllers;

use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\VpsServerResource;
use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Models\Website;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;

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
}
