<?php

namespace App\Providers;

use App\Models\AlertHistory;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Support\MonitorFormat;
use Carbon\Carbon;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.app', function (\Illuminate\View\View $view): void {
            $lastCheckedAt = null;
            $shellNotifications = [];

            try {
                $latestWebsiteCheck = Website::query()->max('last_checked_at');
                $latestVpsCheck = VpsServer::query()->max('last_checked_at');
                $lastCheckedAt = collect([$latestWebsiteCheck, $latestVpsCheck])
                    ->filter()
                    ->map(fn ($dt): Carbon => Carbon::parse($dt))
                    ->sortDesc()
                    ->first();

                $alertItems = AlertHistory::query()
                    ->orderByDesc('sent_at')
                    ->orderByDesc('id')
                    ->limit(8)
                    ->get()
                    ->map(function (AlertHistory $item): array {
                        $badge = match ($item->alert_type) {
                            'recovery' => 'Pemulihan WA',
                            'test' => 'Uji Coba WA',
                            default => 'Alert WA',
                        };

                        return [
                            'id' => 'alert-'.$item->id,
                            'badge' => $badge,
                            'title' => $item->target_name,
                            'message' => Str::limit(preg_replace('/\s+/', ' ', (string) $item->message) ?? '', 110),
                            'tone' => $item->is_success
                                ? ($item->alert_type === 'incident' ? 'danger' : 'ok')
                                : 'danger',
                            'time_wib' => MonitorFormat::logTimestamp($item->sent_at),
                            'sort_ts' => $item->sent_at?->timestamp ?? 0,
                            'url' => $item->error_log_id
                                ? route('logs.index', ['inspect' => $item->error_log_id])
                                : route('notifications.index'),
                        ];
                    });

                $checkItems = MonitoringLog::query()
                    ->orderByDesc('checked_at')
                    ->orderByDesc('id')
                    ->limit(8)
                    ->get()
                    ->map(function (MonitoringLog $item): array {
                        return [
                            'id' => 'check-'.$item->id,
                            'badge' => 'Cek Otomatis',
                            'title' => $item->target_name,
                            'message' => $item->summary ?: $item->status,
                            'tone' => $item->is_healthy ? 'ok' : 'danger',
                            'time_wib' => MonitorFormat::logTimestamp($item->checked_at),
                            'sort_ts' => $item->checked_at?->timestamp ?? 0,
                            'url' => route('notifications.index', ['tab' => 'checks']),
                        ];
                    });

                $shellNotifications = $alertItems
                    ->concat($checkItems)
                    ->sortByDesc('sort_ts')
                    ->take(10)
                    ->values()
                    ->all();
            } catch (Throwable) {
                $lastCheckedAt = null;
                $shellNotifications = [];
            }

            $view->with([
                'shellLastCheckedIso' => $lastCheckedAt?->toIso8601String(),
                'shellLastCheckedWib' => MonitorFormat::timeWib($lastCheckedAt, true),
                'shellNotifications' => $shellNotifications,
            ]);
        });
    }
}
