<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreVpsRequest;
use App\Http\Requests\UpdateVpsRequest;
use App\Http\Resources\VpsServerResource;
use App\Models\VpsServer;
use App\Services\IncidentService;
use App\Services\VpsMonitorService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class VpsController extends Controller
{
    public function __construct(
        protected VpsMonitorService $vpsMonitorService,
        protected IncidentService $incidentService
    ) {}

    public function index(): View
    {
        $serverModels = VpsServer::query()->orderBy('id')->get();
        $servers = VpsServerResource::collection($serverModels)->resolve();

        $meta = [
            'total' => $serverModels->count(),
            'aman' => $serverModels->where('status', 'aman')->count(),
            'warning' => $serverModels->whereIn('status', ['warning', 'penuh'])->count(),
            'penuh' => $serverModels->where('status', 'penuh')->count(),
            'pending' => $serverModels->where('status', 'pending')->count(),
        ];

        return view('vps.index', compact('servers', 'meta'));
    }

    public function store(StoreVpsRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        VpsServer::query()->create([
            'name' => $validated['name'],
            'ip_address' => $validated['ip_address'],
            'agent_endpoint_url' => $validated['agent_endpoint_url'],
            'threshold_percent' => (int) $validated['threshold_percent'],
            'check_interval_minutes' => (int) ($validated['check_interval_minutes'] ?? 5),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'cpu_usage' => 0,
            'ram_usage' => 0,
            'disk_usage' => 0,
            'uptime' => null,
            'status' => 'pending',
        ]);

        return redirect()->route('vps.index')->with('success', 'Server VPS berhasil didaftarkan.');
    }

    public function update(UpdateVpsRequest $request, VpsServer $vpsServer): RedirectResponse
    {
        $validated = $request->validated();
        $threshold = (int) $validated['threshold_percent'];

        $status = $vpsServer->status;
        if ($vpsServer->last_checked_at !== null && $status !== 'pending') {
            $status = $this->vpsMonitorService->evaluateStatus(
                (float) $vpsServer->cpu_usage,
                (float) $vpsServer->ram_usage,
                (float) $vpsServer->disk_usage,
                $threshold
            );
        }

        $vpsServer->update([
            'name' => $validated['name'],
            'ip_address' => $validated['ip_address'],
            'agent_endpoint_url' => $validated['agent_endpoint_url'],
            'threshold_percent' => $threshold,
            'check_interval_minutes' => (int) ($validated['check_interval_minutes'] ?? $vpsServer->check_interval_minutes ?? 5),
            'is_active' => (bool) ($validated['is_active'] ?? $vpsServer->is_active ?? true),
            'status' => $status,
        ]);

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
}
