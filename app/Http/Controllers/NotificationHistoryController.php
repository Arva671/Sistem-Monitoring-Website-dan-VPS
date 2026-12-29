<?php

namespace App\Http\Controllers;

use App\Models\AlertHistory;
use App\Models\MonitoringLog;
use App\Support\MonitorFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NotificationHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $tab = $request->string('tab')->toString();
        if (! in_array($tab, ['alerts', 'checks'], true)) {
            $tab = 'alerts';
        }

        $alertType = $request->string('alert_type')->toString();
        if (! in_array($alertType, ['recap', 'incident', 'recovery', 'test'], true)) {
            $alertType = '';
        }

        $delivery = $request->string('delivery')->toString();
        if (! in_array($delivery, ['success', 'failed'], true)) {
            $delivery = '';
        }

        $health = $request->string('health')->toString();
        if (! in_array($health, ['healthy', 'problem'], true)) {
            $health = '';
        }

        $search = trim($request->string('search')->toString());

        $alertsQuery = AlertHistory::query()
            ->orderByDesc('sent_at')
            ->orderByDesc('id');

        if ($alertType !== '') {
            $alertsQuery->where('alert_type', $alertType);
        }

        if ($delivery === 'success') {
            $alertsQuery->where('is_success', true);
        } elseif ($delivery === 'failed') {
            $alertsQuery->where('is_success', false);
        }

        if ($search !== '') {
            $term = '%'.$search.'%';
            $alertsQuery->where(function (Builder $q) use ($term): void {
                $q->whereLike('target_name', $term, caseSensitive: false)
                    ->orWhereLike('recipient', $term, caseSensitive: false)
                    ->orWhereLike('message', $term, caseSensitive: false)
                    ->orWhereLike('error_message', $term, caseSensitive: false);
            });
        }

        $alerts = $alertsQuery->limit(50)->get()->map(function (AlertHistory $item): array {
            $isArticleRecap = $item->alert_type === 'recap'
                && str_starts_with((string) $item->target_name, 'Rekap Artikel');

            $typeMeta = match (true) {
                $isArticleRecap => ['label' => 'Rekap Artikel Terbaru', 'tone' => 'tone-ok'],
                $item->alert_type === 'recap' => ['label' => 'Rekap Error 3 Jam', 'tone' => 'tone-warn'],
                $item->alert_type === 'recovery' => ['label' => 'Pemulihan Sistem', 'tone' => 'tone-ok'],
                $item->alert_type === 'test' => ['label' => 'Uji Coba Gateway', 'tone' => 'tone-accent'],
                default => ['label' => 'Alert Insiden', 'tone' => 'tone-danger'],
            };

            return [
                'id' => $item->id,
                'error_log_id' => $item->error_log_id,
                'target_type' => $item->target_type,
                'target_name' => $item->target_name,
                'alert_type' => $item->alert_type,
                'type_label' => $typeMeta['label'],
                'type_tone' => $typeMeta['tone'],
                'recipient' => $item->recipient,
                'message' => $item->message,
                'message_preview' => Str::limit(preg_replace('/\s+/', ' ', (string) $item->message) ?? '', 110),
                'is_success' => (bool) $item->is_success,
                'http_status' => $item->http_status,
                'error_message' => $item->error_message,
                'sent_table' => MonitorFormat::logTimestamp($item->sent_at),
                'sent_drawer' => MonitorFormat::drawerTimestamp($item->sent_at),
            ];
        })->all();

        $checksQuery = MonitoringLog::query()
            ->orderByDesc('checked_at')
            ->orderByDesc('id');

        if ($health === 'healthy') {
            $checksQuery->where('is_healthy', true);
        } elseif ($health === 'problem') {
            $checksQuery->where('is_healthy', false);
        }

        if ($search !== '') {
            $term = '%'.$search.'%';
            $checksQuery->where(function (Builder $q) use ($term): void {
                $q->whereLike('target_name', $term, caseSensitive: false)
                    ->orWhereLike('summary', $term, caseSensitive: false)
                    ->orWhereLike('status', $term, caseSensitive: false);
            });
        }

        $checks = $checksQuery->limit(50)->get()->map(function (MonitoringLog $item): array {
            return [
                'id' => $item->id,
                'target_type' => $item->target_type,
                'target_name' => $item->target_name,
                'status' => $item->status,
                'is_healthy' => (bool) $item->is_healthy,
                'http_status' => $item->http_status,
                'response_time' => MonitorFormat::responseTime($item->response_time_ms),
                'summary' => $item->summary ?: $item->status,
                'checked_table' => MonitorFormat::logTimestamp($item->checked_at),
                'checked_wib' => MonitorFormat::timeWib($item->checked_at, true),
            ];
        })->all();

        $meta = [
            'total_alerts' => AlertHistory::query()->count(),
            'sent_alerts' => AlertHistory::query()->where('is_success', true)->count(),
            'failed_alerts' => AlertHistory::query()->where('is_success', false)->count(),
            'checks_24h' => MonitoringLog::query()->where('checked_at', '>=', now()->subDay())->count(),
        ];

        $filters = [
            'tab' => $tab,
            'alert_type' => $alertType,
            'delivery' => $delivery,
            'health' => $health,
            'search' => $search,
        ];

        return view('notifications.index', compact('alerts', 'checks', 'meta', 'filters'));
    }
}
