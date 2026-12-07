<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\VpsServer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

class VpsMonitorService
{
    public function __construct(
        protected FonnteService $fonnteService
    ) {}

    /**
     * Check all registered VPS servers sequentially.
     */
    public function checkAll(): Collection
    {
        $servers = VpsServer::query()->orderBy('id')->get();

        foreach ($servers as $server) {
            $this->checkServer($server);
        }

        return VpsServer::query()->orderByDesc('created_at')->get();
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
                    'last_checked_at' => now(),
                ]);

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

            $vps->update([
                'cpu_usage' => $cpu,
                'ram_usage' => $ram,
                'disk_usage' => $disk,
                'uptime' => $uptime,
                'status' => $status,
                'last_checked_at' => now(),
            ]);

            if (in_array($status, ['warning', 'penuh'], true)) {
                $peakLabel = $this->identifyPeakResource($cpu, $ram, $disk);
                $summary = sprintf('CPU %.0f%% • RAM %.0f%% • Disk %.0f%%', $cpu, $ram, $disk);

                $this->recordVpsIncident(
                    $vps,
                    'N/A',
                    $elapsedMs,
                    implode("\n", [
                        sprintf('Target: %s (%s)', $vps->ip_address, $vps->name),
                        sprintf('CPU Usage: %.1f%% • RAM Usage: %.1f%% • Disk Storage: %.1f%%', $cpu, $ram, $disk),
                        sprintf('Ambang batas: %d%% • Tertinggi: %s', $vps->threshold_percent, $peakLabel),
                    ]),
                    $peakLabel.' ('.$summary.')'
                );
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
                'last_checked_at' => now(),
            ]);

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
    ): ErrorLog {
        $log = ErrorLog::query()->create([
            'target_type' => 'vps',
            'target_id' => $vps->id,
            'target_name' => $vps->name,
            'category' => 'vps_resource_full',
            'http_code' => $httpCode,
            'response_time_ms' => $elapsedMs,
            'initial_url' => $vps->agent_endpoint_url,
            'redirect_url' => null,
            'technical_log' => $technicalLog,
            'wa_sent' => false,
            'status' => 'unresolved',
            'occurred_at' => now(),
        ]);

        $this->fonnteService->sendIncidentAlert($log, $usageSummary);

        return $log;
    }
}
