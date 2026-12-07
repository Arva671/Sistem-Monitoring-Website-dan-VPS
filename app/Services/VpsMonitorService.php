<?php

namespace App\Services;

use App\Models\MonitoringLog;
use App\Models\VpsServer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

class VpsMonitorService
{
    public function __construct(
        protected IncidentService $incidentService
    ) {}

    /**
     * Check all active registered VPS servers sequentially.
     */
    public function checkAll(): Collection
    {
        $servers = VpsServer::query()->active()->orderBy('id')->get();

        foreach ($servers as $server) {
            $this->checkServer($server);
        }

        return VpsServer::query()->orderByDesc('created_at')->get();
    }

    /**
     * Run scheduled checks only on active VPS servers whose interval is due.
     *
     * @return array{checked: int, skipped: int, healthy: int, incidents: int, resolved: int}
     */
    public function checkDue(bool $force = false): array
    {
        $servers = VpsServer::query()->active()->orderBy('id')->get();
        $summary = [
            'checked' => 0,
            'skipped' => 0,
            'healthy' => 0,
            'incidents' => 0,
            'resolved' => 0,
        ];

        $now = now();

        foreach ($servers as $server) {
            if (! $force && ! $server->isDueForCheck($now)) {
                $summary['skipped']++;

                continue;
            }

            $wasUnhealthy = in_array($server->status, ['warning', 'penuh'], true);
            $checked = $this->checkServer($server);
            $summary['checked']++;

            if ($checked->status === 'aman') {
                $summary['healthy']++;
                if ($wasUnhealthy) {
                    $summary['resolved']++;
                }
            } else {
                $summary['incidents']++;
            }
        }

        return $summary;
    }

    /**
     * Fetch CPU, RAM, Disk, and Uptime metrics from a VPS monitoring agent
     * endpoint and evaluate them against the configured threshold percentage.
     */
    public function checkServer(VpsServer $vps): VpsServer
    {
        $startNs = hrtime(true);

        try {
            $response = Http::timeout(10)
                ->connectTimeout(6)
                ->withoutVerifying()
                ->acceptJson()
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media VPS Probe)',
                ])
                ->get($vps->agent_endpoint_url);

            $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            if (! $response->successful()) {
                $this->recordVpsIncident(
                    $vps,
                    sprintf('HTTP %d', $response->status()),
                    $elapsedMs,
                    implode("\n", [
                        sprintf('Target: %s (%s)', $vps->name, $vps->ip_address),
                        sprintf('GET %s', $vps->agent_endpoint_url),
                        sprintf('Agent Monitoring gagal merespons (HTTP %d).', $response->status()),
                    ]),
                    'Endpoint agent tidak merespons (HTTP '.$response->status().')'
                );

                $vps->update([
                    'status' => 'warning',
                    'consecutive_failures' => (int) $vps->consecutive_failures + 1,
                    'last_checked_at' => now(),
                ]);

                $this->recordTelemetry($vps->fresh(), false, $elapsedMs, 'Agent error HTTP '.$response->status());

                return $vps->fresh();
            }

            $payload = $response->json();
            $data = is_array($payload) && isset($payload['data']) && is_array($payload['data'])
                ? $payload['data']
                : (is_array($payload) ? $payload : []);

            $cpu = $this->clampPercentage($data['cpu_usage'] ?? $data['cpu'] ?? $vps->cpu_usage ?? 0);
            $ram = $this->clampPercentage($data['ram_usage'] ?? $data['ram'] ?? $data['memory_usage'] ?? $data['memory'] ?? $vps->ram_usage ?? 0);
            $disk = $this->clampPercentage($data['disk_usage'] ?? $data['disk'] ?? $data['storage'] ?? $vps->disk_usage ?? 0);
            $uptime = isset($data['uptime']) && is_string($data['uptime']) && trim($data['uptime']) !== ''
                ? trim($data['uptime'])
                : ($vps->uptime ?: 'Aktif');

            $status = $this->evaluateStatus($cpu, $ram, $disk, (int) $vps->threshold_percent);
            $isHealthy = $status === 'aman';

            $vps->update([
                'cpu_usage' => $cpu,
                'ram_usage' => $ram,
                'disk_usage' => $disk,
                'uptime' => $uptime,
                'status' => $status,
                'consecutive_failures' => $isHealthy ? 0 : ((int) $vps->consecutive_failures + 1),
                'last_checked_at' => now(),
            ]);

            $summaryText = sprintf('CPU %.0f%% • RAM %.0f%% • Disk %.0f%%', $cpu, $ram, $disk);
            $this->recordTelemetry($vps->fresh(), $isHealthy, $elapsedMs, $summaryText);

            if (! $isHealthy) {
                $peakLabel = $this->identifyPeakResource($cpu, $ram, $disk);

                $this->recordVpsIncident(
                    $vps,
                    'N/A',
                    $elapsedMs,
                    implode("\n", [
                        sprintf('Target: %s (%s)', $vps->ip_address, $vps->name),
                        sprintf('CPU Usage: %.1f%% • RAM Usage: %.1f%% • Disk Storage: %.1f%%', $cpu, $ram, $disk),
                        sprintf('Ambang batas: %d%% • Tertinggi: %s', $vps->threshold_percent, $peakLabel),
                    ]),
                    $peakLabel.' ('.$summaryText.')'
                );
            } else {
                $this->incidentService->resolveTargetIncidents('vps', $vps->id, $vps->name, $summaryText);
            }

            return $vps->fresh();
        } catch (Throwable $e) {
            $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $cleanError = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? $e->getMessage());

            $this->recordVpsIncident(
                $vps,
                'Agent Timeout',
                $elapsedMs,
                implode("\n", [
                    sprintf('Target: %s (%s)', $vps->ip_address, $vps->name),
                    sprintf('Agent Endpoint: %s', $vps->agent_endpoint_url),
                    'Gagal mengambil metrik resource: '.mb_substr($cleanError, 0, 200),
                ]),
                'Agent monitoring tidak terjangkau'
            );

            $vps->update([
                'status' => 'warning',
                'consecutive_failures' => (int) $vps->consecutive_failures + 1,
                'last_checked_at' => now(),
            ]);

            $this->recordTelemetry($vps->fresh(), false, $elapsedMs, 'Agent monitoring tidak terjangkau');

            return $vps->fresh();
        }
    }

    /**
     * Determine VPS health status (`aman` | `warning` | `penuh`) against threshold.
     */
    public function evaluateStatus(float $cpu, float $ram, float $disk, int $threshold): string
    {
        $maxUsage = max($cpu, $ram, $disk);
        $criticalThreshold = max(90, $threshold);

        if ($maxUsage >= $criticalThreshold) {
            return 'penuh';
        }

        if ($maxUsage >= $threshold) {
            return 'warning';
        }

        return 'aman';
    }

    protected function clampPercentage(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.0;
        }

        return round(max(0.0, min(100.0, (float) $value)), 1);
    }

    protected function identifyPeakResource(float $cpu, float $ram, float $disk): string
    {
        if ($disk >= $cpu && $disk >= $ram) {
            return sprintf('Disk Storage %.0f%%', $disk);
        }

        if ($ram >= $cpu && $ram >= $disk) {
            return sprintf('RAM Usage %.0f%%', $ram);
        }

        return sprintf('CPU Usage %.0f%%', $cpu);
    }

    protected function recordVpsIncident(
        VpsServer $vps,
        string $httpCode,
        int $elapsedMs,
        string $technicalLog,
        string $usageSummary
    ): void {
        $this->incidentService->recordOrUpdateIncident('vps', $vps->id, $vps->name, [
            'category' => 'vps_resource_full',
            'http_code' => $httpCode,
            'response_time_ms' => $elapsedMs,
            'initial_url' => $vps->agent_endpoint_url,
            'redirect_url' => null,
            'technical_log' => $technicalLog,
        ], $usageSummary);
    }

    protected function recordTelemetry(VpsServer $vps, bool $isHealthy, int $elapsedMs, string $summary): void
    {
        MonitoringLog::query()->create([
            'target_type' => 'vps',
            'target_id' => $vps->id,
            'target_name' => $vps->name,
            'check_category' => 'vps_metrics',
            'status' => $vps->status,
            'is_healthy' => $isHealthy,
            'response_time_ms' => $elapsedMs,
            'cpu_usage' => $vps->cpu_usage,
            'ram_usage' => $vps->ram_usage,
            'disk_usage' => $vps->disk_usage,
            'summary' => $summary,
            'details' => [
                'ip_address' => $vps->ip_address,
                'threshold_percent' => $vps->threshold_percent,
                'uptime' => $vps->uptime,
            ],
            'checked_at' => now(),
        ]);
    }
}
