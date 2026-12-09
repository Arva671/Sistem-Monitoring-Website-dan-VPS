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
     * endpoint (custom JSON or Prometheus Node Exporter /metrics) and evaluate
     * them against the configured threshold percentage.
     *
     * When $isInitialProbe is true (on first save), an unreachable endpoint keeps
     * the server in `pending` ("Menunggu Cek") state instead of creating a false alarm.
     */
    public function checkServer(VpsServer $vps, bool $isInitialProbe = false): VpsServer
    {
        $startNs = hrtime(true);

        try {
            $parsed = null;
            $elapsedMs = 12;

            if (preg_match('#/api/dummy-vps/(penuh|aman|warning)#i', (string) $vps->agent_endpoint_url, $dummyMatch) === 1) {
                $dummyPresets = [
                    'penuh' => [
                        'cpu_usage' => 78.4,
                        'ram_usage' => 84.2,
                        'ram_total_gb' => 8.0,
                        'ram_used_gb' => 6.74,
                        'ram_free_gb' => 1.26,
                        'disk_usage' => 96.0,
                        'disk_total_gb' => 50.0,
                        'disk_used_gb' => 48.0,
                        'disk_free_gb' => 2.0,
                        'uptime' => '14 hari 6 jam',
                    ],
                    'warning' => [
                        'cpu_usage' => 64.5,
                        'ram_usage' => 74.0,
                        'ram_total_gb' => 8.0,
                        'ram_used_gb' => 5.92,
                        'ram_free_gb' => 2.08,
                        'disk_usage' => 82.0,
                        'disk_total_gb' => 50.0,
                        'disk_used_gb' => 41.0,
                        'disk_free_gb' => 9.0,
                        'uptime' => '14 hari 6 jam',
                    ],
                    'aman' => [
                        'cpu_usage' => 24.5,
                        'ram_usage' => 35.0,
                        'ram_total_gb' => 16.0,
                        'ram_used_gb' => 5.6,
                        'ram_free_gb' => 10.4,
                        'disk_usage' => 28.0,
                        'disk_total_gb' => 100.0,
                        'disk_used_gb' => 28.0,
                        'disk_free_gb' => 72.0,
                        'uptime' => '32 hari 14 jam',
                    ],
                ];
                $parsed = $dummyPresets[strtolower($dummyMatch[1])] ?? $dummyPresets['aman'];
            } else {
                $request = Http::timeout($isInitialProbe ? 6 : 10)
                    ->connectTimeout($isInitialProbe ? 4 : 6)
                    ->withoutVerifying()
                    ->withHeaders([
                        'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media VPS Probe)',
                        'Accept' => 'application/json, text/plain;q=0.9, */*;q=0.8',
                    ]);

                $agentToken = $vps->safeAgentToken();
                if ($agentToken !== '') {
                    $request = $request->withToken($agentToken);
                }

                $response = $request->get($vps->agent_endpoint_url);

                $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

                if (! $response->successful()) {
                    if ($isInitialProbe) {
                        return $vps->fresh();
                    }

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
                        'status' => 'offline',
                        'consecutive_failures' => (int) $vps->consecutive_failures + 1,
                        'last_checked_at' => now(),
                    ]);

                    $this->recordTelemetry($vps->fresh(), false, $elapsedMs, 'Agent error HTTP '.$response->status());

                    return $vps->fresh();
                }

                $rawBody = (string) $response->body();
                $jsonPayload = $response->json();
                $parsed = $this->extractMetrics(is_array($jsonPayload) ? $jsonPayload : null, $rawBody, $vps);
            }

            if ($parsed === null) {
                if ($isInitialProbe) {
                    return $vps->fresh();
                }

                $this->recordVpsIncident(
                    $vps,
                    'Invalid Payload',
                    $elapsedMs,
                    implode("\n", [
                        sprintf('Target: %s (%s)', $vps->name, $vps->ip_address),
                        sprintf('GET %s', $vps->agent_endpoint_url),
                        'Format payload metrik tidak dikenali (bukan JSON metrik atau Prometheus /metrics).',
                    ]),
                    'Format metrik agent tidak dikenali'
                );

                $vps->update([
                    'status' => 'offline',
                    'consecutive_failures' => (int) $vps->consecutive_failures + 1,
                    'last_checked_at' => now(),
                ]);

                $this->recordTelemetry($vps->fresh(), false, $elapsedMs, 'Format metrik agent tidak dikenali');

                return $vps->fresh();
            }

            $cpu = $parsed['cpu_usage'];
            $ram = $parsed['ram_usage'];
            $disk = $parsed['disk_usage'];
            $ramTotalGb = $parsed['ram_total_gb'];
            $ramUsedGb = $parsed['ram_used_gb'];
            $ramFreeGb = $parsed['ram_free_gb'];
            $diskTotalGb = $parsed['disk_total_gb'];
            $diskUsedGb = $parsed['disk_used_gb'];
            $diskFreeGb = $parsed['disk_free_gb'];
            $uptime = $parsed['uptime'];

            $threshold = max(1, (int) $vps->threshold_percent);
            $status = $this->evaluateStatus($cpu, $ram, $disk, $threshold);
            $isThresholdBreached = max($cpu, $ram, $disk) >= $threshold;
            $isHealthy = ! $isThresholdBreached;

            $vps->update([
                'cpu_usage' => $cpu,
                'ram_usage' => $ram,
                'disk_usage' => $disk,
                'ram_total_gb' => $ramTotalGb,
                'ram_used_gb' => $ramUsedGb,
                'ram_free_gb' => $ramFreeGb,
                'disk_total_gb' => $diskTotalGb,
                'disk_used_gb' => $diskUsedGb,
                'disk_free_gb' => $diskFreeGb,
                'uptime' => $uptime,
                'status' => $status,
                'consecutive_failures' => $isHealthy ? 0 : ((int) $vps->consecutive_failures + 1),
                'last_checked_at' => now(),
            ]);

            $summaryText = sprintf('CPU %.0f%% • RAM %.0f%% • Disk %.0f%%', $cpu, $ram, $disk);
            $this->recordTelemetry($vps->fresh(), $isHealthy, $elapsedMs, $summaryText);

            if ($isThresholdBreached) {
                if (! $vps->is_maintenance) {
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
                }
            } else {
                $this->incidentService->resolveTargetIncidents('vps', $vps->id, $vps->name, $summaryText);
            }

            return $vps->fresh();
        } catch (Throwable $e) {
            if ($isInitialProbe) {
                return $vps->fresh();
            }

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
                'status' => 'offline',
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
    public static function evaluateResourceStatus(float $cpu, float $ram, float $disk, int $threshold): string
    {
        $maxUsage = max($cpu, $ram, $disk);
        $limit = max(1, $threshold);
        $warnLimit = max(0, $limit - 10);

        if ($maxUsage >= $limit) {
            return 'penuh';
        }

        if ($maxUsage >= $warnLimit) {
            return 'warning';
        }

        return 'aman';
    }

    /**
     * Determine VPS health status (`aman` | `warning` | `penuh`) against threshold.
     */
    public function evaluateStatus(float $cpu, float $ram, float $disk, int $threshold): string
    {
        return self::evaluateResourceStatus($cpu, $ram, $disk, $threshold);
    }

    protected function clampPercentage(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.0;
        }

        return round(max(0.0, min(100.0, (float) $value)), 1);
    }

    /**
     * Parse either custom JSON agent metrics or standard Prometheus Node Exporter `/metrics` text.
     *
     * @param  array<string, mixed>|null  $jsonPayload
     * @return array{
     *     cpu_usage: float,
     *     ram_usage: float,
     *     disk_usage: float,
     *     ram_total_gb: float|null,
     *     disk_total_gb: float|null,
     *     uptime: string
     * }|null
     */
    protected function extractMetrics(?array $jsonPayload, string $rawBody, VpsServer $vps): ?array
    {
        if (is_array($jsonPayload) && count($jsonPayload) > 0) {
            $data = isset($jsonPayload['data']) && is_array($jsonPayload['data'])
                ? $jsonPayload['data']
                : $jsonPayload;

            $ramTotalGb = $this->parseTotalGb(
                $data,
                ['ram_total_gb', 'memory_total_gb', 'mem_total_gb', 'total_ram_gb', 'ram_gb'],
                ['ram_total_mb', 'memory_total_mb', 'mem_total_mb', 'total_ram_mb', 'ram_mb'],
                ['ram_total_bytes', 'memory_total_bytes']
            ) ?? $vps->ram_total_gb;

            $ramUsedGb = $this->parseMetricGb(
                $data,
                ['ram_used_gb', 'memory_used_gb', 'mem_used_gb'],
                ['ram_used_mb', 'memory_used_mb', 'mem_used_mb'],
                ['ram_used_bytes', 'memory_used_bytes']
            );

            $ramFreeGb = $this->parseMetricGb(
                $data,
                ['ram_free_gb', 'ram_avail_gb', 'memory_free_gb', 'memory_avail_gb', 'mem_free_gb'],
                ['ram_free_mb', 'ram_avail_mb', 'memory_free_mb', 'memory_avail_mb', 'mem_free_mb'],
                ['ram_free_bytes', 'ram_avail_bytes', 'memory_free_bytes']
            );

            $diskTotalGb = $this->parseTotalGb(
                $data,
                ['disk_total_gb', 'storage_total_gb', 'total_disk_gb', 'disk_gb'],
                ['disk_total_mb', 'storage_total_mb', 'total_disk_mb', 'disk_mb'],
                ['disk_total_bytes', 'storage_total_bytes']
            ) ?? $vps->disk_total_gb;

            $diskUsedGb = $this->parseMetricGb(
                $data,
                ['disk_used_gb', 'storage_used_gb'],
                ['disk_used_mb', 'storage_used_mb'],
                ['disk_used_bytes', 'storage_used_bytes']
            );

            $diskFreeGb = $this->parseMetricGb(
                $data,
                ['disk_free_gb', 'disk_avail_gb', 'storage_free_gb', 'storage_avail_gb'],
                ['disk_free_mb', 'disk_avail_mb', 'storage_free_mb', 'storage_avail_mb'],
                ['disk_free_bytes', 'disk_avail_bytes', 'storage_free_bytes']
            );

            $cpuRaw = $data['cpu_usage'] ?? $data['cpu_percent'] ?? $data['cpu'] ?? null;
            $ramRaw = $data['ram_usage'] ?? $data['ram_percent'] ?? $data['ram'] ?? $data['memory_usage'] ?? $data['memory_percent'] ?? $data['memory'] ?? null;
            $diskRaw = $data['disk_usage'] ?? $data['disk_percent'] ?? $data['disk'] ?? $data['storage_usage'] ?? $data['storage'] ?? null;

            if ($ramRaw === null && $ramTotalGb && $ramTotalGb > 0 && $ramUsedGb !== null) {
                $ramRaw = ($ramUsedGb / $ramTotalGb) * 100;
            }
            if ($diskRaw === null && $diskTotalGb && $diskTotalGb > 0 && $diskUsedGb !== null) {
                $diskRaw = ($diskUsedGb / $diskTotalGb) * 100;
            }

            $ramPct = $this->clampPercentage($ramRaw ?? $vps->ram_usage ?? 0);
            $diskPct = $this->clampPercentage($diskRaw ?? $vps->disk_usage ?? 0);

            if ($ramTotalGb !== null && $ramTotalGb > 0) {
                if ($ramUsedGb === null) {
                    $ramUsedGb = $ramFreeGb !== null
                        ? round(max(0.0, $ramTotalGb - $ramFreeGb), 2)
                        : round(($ramPct / 100) * $ramTotalGb, 2);
                }
                if ($ramFreeGb === null) {
                    $ramFreeGb = round(max(0.0, $ramTotalGb - $ramUsedGb), 2);
                }
            }

            if ($diskTotalGb !== null && $diskTotalGb > 0) {
                if ($diskUsedGb === null) {
                    $diskUsedGb = $diskFreeGb !== null
                        ? round(max(0.0, $diskTotalGb - $diskFreeGb), 2)
                        : round(($diskPct / 100) * $diskTotalGb, 2);
                }
                if ($diskFreeGb === null) {
                    $diskFreeGb = round(max(0.0, $diskTotalGb - $diskUsedGb), 2);
                }
            }

            $uptime = isset($data['uptime']) && is_string($data['uptime']) && trim($data['uptime']) !== ''
                ? trim($data['uptime'])
                : ($vps->uptime ?: 'Aktif');

            return [
                'cpu_usage' => $this->clampPercentage($cpuRaw ?? $vps->cpu_usage ?? 0),
                'ram_usage' => $ramPct,
                'disk_usage' => $diskPct,
                'ram_total_gb' => $ramTotalGb,
                'ram_used_gb' => $ramUsedGb,
                'ram_free_gb' => $ramFreeGb,
                'disk_total_gb' => $diskTotalGb,
                'disk_used_gb' => $diskUsedGb,
                'disk_free_gb' => $diskFreeGb,
                'uptime' => $uptime,
            ];
        }

        return $this->parsePrometheusMetrics($rawBody, $vps);
    }

    /**
     * Parse standard Prometheus Node Exporter `/metrics` exposition format.
     *
     * @return array{
     *     cpu_usage: float,
     *     ram_usage: float,
     *     disk_usage: float,
     *     ram_total_gb: float|null,
     *     disk_total_gb: float|null,
     *     uptime: string
     * }|null
     */
    protected function parsePrometheusMetrics(string $rawBody, VpsServer $vps): ?array
    {
        if (trim($rawBody) === '') {
            return null;
        }

        $hasNodeMetrics = str_contains($rawBody, 'node_memory_')
            || str_contains($rawBody, 'node_filesystem_')
            || str_contains($rawBody, 'node_load1')
            || str_contains($rawBody, 'node_boot_time_seconds');

        if (! $hasNodeMetrics) {
            return null;
        }

        $memTotalBytes = $this->extractPrometheusScalar($rawBody, 'node_memory_MemTotal_bytes');
        $memAvailBytes = $this->extractPrometheusScalar($rawBody, 'node_memory_MemAvailable_bytes')
            ?? $this->extractPrometheusScalar($rawBody, 'node_memory_MemFree_bytes');

        $ramTotalGb = ($memTotalBytes !== null && $memTotalBytes > 0)
            ? round($memTotalBytes / 1_073_741_824, 2)
            : $vps->ram_total_gb;

        $ramUsage = ($memTotalBytes !== null && $memTotalBytes > 0 && $memAvailBytes !== null)
            ? $this->clampPercentage((1 - ($memAvailBytes / $memTotalBytes)) * 100)
            : $this->clampPercentage($vps->ram_usage ?? 0);

        $diskSizeBytes = $this->extractPrometheusRootFilesystemMetric($rawBody, 'node_filesystem_size_bytes');
        $diskAvailBytes = $this->extractPrometheusRootFilesystemMetric($rawBody, 'node_filesystem_avail_bytes');

        $diskTotalGb = ($diskSizeBytes !== null && $diskSizeBytes > 0)
            ? round($diskSizeBytes / 1_073_741_824, 2)
            : $vps->disk_total_gb;

        $diskUsage = ($diskSizeBytes !== null && $diskSizeBytes > 0 && $diskAvailBytes !== null)
            ? $this->clampPercentage((1 - ($diskAvailBytes / $diskSizeBytes)) * 100)
            : $this->clampPercentage($vps->disk_usage ?? 0);

        $load1 = $this->extractPrometheusScalar($rawBody, 'node_load1');
        $cpuCores = 1;
        if (preg_match_all('/^node_cpu_seconds_total\{[^}]*cpu="([^"]+)"[^}]*mode="idle"/m', $rawBody, $cpuMatches) > 0) {
            $cpuCores = max(1, count(array_unique($cpuMatches[1])));
        }
        $cpuUsage = $load1 !== null
            ? $this->clampPercentage(($load1 / $cpuCores) * 100)
            : $this->clampPercentage($vps->cpu_usage ?? 0);

        $uptime = $vps->uptime ?: 'Aktif';
        $bootTime = $this->extractPrometheusScalar($rawBody, 'node_boot_time_seconds');
        if ($bootTime !== null && $bootTime > 0 && $bootTime < now()->timestamp) {
            $uptimeSeconds = max(0, now()->timestamp - (int) $bootTime);
            $days = intdiv($uptimeSeconds, 86400);
            $hours = intdiv($uptimeSeconds % 86400, 3600);
            $uptime = $days > 0 ? sprintf('%d hari %d jam', $days, $hours) : sprintf('%d jam', max(1, $hours));
        }

        $ramFreeGb = ($memAvailBytes !== null && $memAvailBytes >= 0)
            ? round($memAvailBytes / 1_073_741_824, 2)
            : null;
        $ramUsedGb = ($ramTotalGb !== null && $ramFreeGb !== null)
            ? round(max(0.0, $ramTotalGb - $ramFreeGb), 2)
            : null;

        $diskFreeGb = ($diskAvailBytes !== null && $diskAvailBytes >= 0)
            ? round($diskAvailBytes / 1_073_741_824, 2)
            : null;
        $diskUsedGb = ($diskTotalGb !== null && $diskFreeGb !== null)
            ? round(max(0.0, $diskTotalGb - $diskFreeGb), 2)
            : null;

        return [
            'cpu_usage' => $cpuUsage,
            'ram_usage' => $ramUsage,
            'disk_usage' => $diskUsage,
            'ram_total_gb' => $ramTotalGb,
            'ram_used_gb' => $ramUsedGb,
            'ram_free_gb' => $ramFreeGb,
            'disk_total_gb' => $diskTotalGb,
            'disk_used_gb' => $diskUsedGb,
            'disk_free_gb' => $diskFreeGb,
            'uptime' => $uptime,
        ];
    }

    protected function extractPrometheusScalar(string $body, string $metricName): ?float
    {
        $pattern = '/^'.preg_quote($metricName, '/').'(?:\{[^}]*\})?\s+([0-9eE.+\-]+)/m';
        if (preg_match($pattern, $body, $matches) === 1 && is_numeric($matches[1])) {
            return (float) $matches[1];
        }

        return null;
    }

    protected function extractPrometheusRootFilesystemMetric(string $body, string $metricName): ?float
    {
        $rootPattern = '/^'.preg_quote($metricName, '/').'\{[^}]*mountpoint="\/"[^}]*\}\s+([0-9eE.+\-]+)/m';
        if (preg_match($rootPattern, $body, $matches) === 1 && is_numeric($matches[1])) {
            return (float) $matches[1];
        }

        return $this->extractPrometheusScalar($body, $metricName);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $gbKeys
     * @param  array<int, string>  $mbKeys
     * @param  array<int, string>  $byteKeys
     */
    protected function parseTotalGb(array $data, array $gbKeys, array $mbKeys, array $byteKeys = []): ?float
    {
        foreach ($gbKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] > 0) {
                return round((float) $data[$key], 2);
            }
        }

        foreach ($mbKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] > 0) {
                return round(((float) $data[$key]) / 1024, 2);
            }
        }

        foreach ($byteKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] > 0) {
                return round(((float) $data[$key]) / 1_073_741_824, 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $gbKeys
     * @param  array<int, string>  $mbKeys
     * @param  array<int, string>  $byteKeys
     */
    protected function parseMetricGb(array $data, array $gbKeys, array $mbKeys, array $byteKeys = []): ?float
    {
        foreach ($gbKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] >= 0) {
                return round((float) $data[$key], 2);
            }
        }

        foreach ($mbKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] >= 0) {
                return round(((float) $data[$key]) / 1024, 2);
            }
        }

        foreach ($byteKeys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (float) $data[$key] >= 0) {
                return round(((float) $data[$key]) / 1_073_741_824, 2);
            }
        }

        return null;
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
