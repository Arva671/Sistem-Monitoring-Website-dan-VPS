<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreVpsRequest;
use App\Http\Requests\UpdateVpsRequest;
use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\VpsServerResource;
use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Services\IncidentService;
use App\Services\VpsMonitorService;
use App\Support\MonitorFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VpsController extends Controller
{
    public function __construct(
        protected VpsMonitorService $vpsMonitorService,
        protected IncidentService $incidentService
    ) {}

    public function index(Request $request): View
    {
        $serverModels = VpsServer::query()->orderBy('id')->get();
        $servers = VpsServerResource::collection($serverModels)->resolve();

        $meta = [
            'total' => $serverModels->count(),
            'aman' => $serverModels->filter(fn (VpsServer $s): bool => $s->resolvedStatus() === 'aman')->count(),
            'warning' => $serverModels->filter(fn (VpsServer $s): bool => in_array($s->resolvedStatus(), ['warning', 'penuh'], true))->count(),
            'penuh' => $serverModels->filter(fn (VpsServer $s): bool => $s->resolvedStatus() === 'penuh')->count(),
            'pending' => $serverModels->filter(fn (VpsServer $s): bool => in_array($s->resolvedStatus(), ['pending', 'offline'], true))->count(),
        ];

        $vpsIds = $serverModels->pluck('id')->all();
        $logsByVps = count($vpsIds) > 0
            ? MonitoringLog::query()
                ->where('target_type', 'vps')
                ->whereIn('target_id', $vpsIds)
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('target_id')
            : collect();

        $incidentsByVps = count($vpsIds) > 0
            ? ErrorLog::query()
                ->where('target_type', 'vps')
                ->whereIn('target_id', $vpsIds)
                ->orderByDesc('last_occurred_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('target_id')
            : collect();

        $vpsTelemetry = [];
        foreach ($serverModels as $index => $serverModel) {
            $serverData = $servers[$index];
            $recentSeries = $logsByVps->get($serverModel->id, collect())
                ->take(24)
                ->reverse()
                ->values()
                ->map(function (MonitoringLog $log): array {
                    $wib = MonitorFormat::toWib($log->checked_at);

                    return [
                        'time_label' => $wib ? $wib->format('H:i') : '-',
                        'full_time' => MonitorFormat::drawerTimestamp($log->checked_at),
                        'cpu' => round((float) ($log->cpu_usage ?? 0), 1),
                        'ram' => round((float) ($log->ram_usage ?? 0), 1),
                        'disk' => round((float) ($log->disk_usage ?? 0), 1),
                        'status' => $log->status,
                        'response_time_ms' => $log->response_time_ms,
                    ];
                })
                ->all();

            $recentIncidentModels = $incidentsByVps->get($serverModel->id, collect())->take(3)->values();
            $recentIncidents = ErrorLogResource::collection($recentIncidentModels)->resolve();

            $vpsTelemetry[(string) $serverModel->id] = [
                'server' => array_merge($serverData, [
                    'formatted_last_checked' => MonitorFormat::drawerTimestamp($serverModel->last_checked_at),
                    'status_meta' => MonitorFormat::vpsStatusMeta($serverModel->resolvedStatus()),
                ]),
                'series' => $recentSeries,
                'recent_incidents' => $recentIncidents,
            ];
        }

        $requestedInspectId = $request->integer('inspect');
        $initialInspectId = $requestedInspectId > 0 && isset($vpsTelemetry[(string) $requestedInspectId])
            ? $requestedInspectId
            : null;

        return view('vps.index', compact('servers', 'meta', 'vpsTelemetry', 'initialInspectId'));
    }

    public function store(StoreVpsRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $vps = VpsServer::query()->create([
            'name' => $validated['name'],
            'ip_address' => $validated['ip_address'],
            'agent_endpoint_url' => $validated['agent_endpoint_url'],
            'agent_token' => $validated['agent_token'] ?? null,
            'threshold_percent' => (int) $validated['threshold_percent'],
            'ram_total_gb' => null,
            'disk_total_gb' => null,
            'check_interval_minutes' => (int) ($validated['check_interval_minutes'] ?? 5),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'is_maintenance' => (bool) ($validated['is_maintenance'] ?? false),
            'cpu_usage' => 0,
            'ram_usage' => 0,
            'disk_usage' => 0,
            'uptime' => null,
            'status' => 'pending',
        ]);

        $checked = $this->vpsMonitorService->checkServer($vps, true);

        $message = $checked->status === 'pending'
            ? 'Server VPS berhasil didaftarkan. Endpoint belum merespons sehingga status masih Menunggu Cek.'
            : 'Server VPS berhasil didaftarkan dan metrik kapasitas terdeteksi otomatis.';

        return redirect()->route('vps.index')->with('success', $message);
    }

    public function update(UpdateVpsRequest $request, VpsServer $vpsServer): RedirectResponse
    {
        $validated = $request->validated();
        $threshold = (int) $validated['threshold_percent'];
        $endpointChanged = $vpsServer->agent_endpoint_url !== $validated['agent_endpoint_url'];

        $status = $vpsServer->status;
        if ($vpsServer->last_checked_at !== null && $status !== 'pending') {
            $status = $this->vpsMonitorService->evaluateStatus(
                (float) $vpsServer->cpu_usage,
                (float) $vpsServer->ram_usage,
                (float) $vpsServer->disk_usage,
                $threshold
            );
        }

        $updateData = [
            'name' => $validated['name'],
            'ip_address' => $validated['ip_address'],
            'agent_endpoint_url' => $validated['agent_endpoint_url'],
            'threshold_percent' => $threshold,
            'check_interval_minutes' => (int) ($validated['check_interval_minutes'] ?? $vpsServer->check_interval_minutes ?? 5),
            'is_active' => (bool) ($validated['is_active'] ?? $vpsServer->is_active ?? true),
            'is_maintenance' => (bool) ($validated['is_maintenance'] ?? $vpsServer->is_maintenance ?? false),
            'status' => $status,
        ];

        if (array_key_exists('agent_token', $validated) && filled($validated['agent_token'])) {
            $updateData['agent_token'] = $validated['agent_token'];
        }

        $vpsServer->update($updateData);

        if ($endpointChanged || $vpsServer->ram_total_gb === null || $vpsServer->disk_total_gb === null) {
            $this->vpsMonitorService->checkServer($vpsServer, $vpsServer->status === 'pending');
        }

        return redirect()->route('vps.index')->with('success', 'Konfigurasi Server VPS berhasil diperbarui.');
    }

    public function destroy(VpsServer $vpsServer): RedirectResponse
    {
        $name = $vpsServer->name;
        $this->incidentService->detachDeletedTarget('vps', $vpsServer->id);
        $vpsServer->delete();

        return redirect()->route('vps.index')->with('success', 'Server VPS "'.$name.'" berhasil dihapus.');
    }

    public function check(VpsServer $vpsServer): RedirectResponse
    {
        $checked = $this->vpsMonitorService->checkServer($vpsServer);

        return back()->with('success', 'Metrik Server VPS "'.$checked->name.'" berhasil diperbarui.');
    }

    public function toggleMaintenance(VpsServer $vpsServer): RedirectResponse
    {
        $nextState = ! (bool) $vpsServer->is_maintenance;
        $vpsServer->update(['is_maintenance' => $nextState]);

        return back()->with(
            'success',
            $nextState
                ? 'Mode Maintenance diaktifkan untuk "'.$vpsServer->name.'" (alert WhatsApp dibungkam sementara).'
                : 'Mode Maintenance dinonaktifkan untuk "'.$vpsServer->name.'".'
        );
    }
}
