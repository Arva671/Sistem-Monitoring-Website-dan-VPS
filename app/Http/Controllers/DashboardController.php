<?php

namespace App\Http\Controllers;

use App\Http\Resources\ErrorLogResource;
use App\Http\Resources\VpsServerResource;
use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Services\AiDiagnosisService;
use App\Support\MonitorFormat;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
        $healthyVps = $vpsModels->filter(fn (VpsServer $s): bool => $s->resolvedStatus() === 'aman')->count();
        $warningVps = $vpsModels->filter(fn (VpsServer $s): bool => in_array($s->resolvedStatus(), ['warning', 'penuh'], true))->count();
        $criticalVps = $vpsModels->filter(fn (VpsServer $s): bool => $s->resolvedStatus() === 'penuh')->count();
        $pendingVps = $vpsModels->filter(fn (VpsServer $s): bool => in_array($s->resolvedStatus(), ['pending', 'offline'], true))->count();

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
        $dashboardAnalytics = $this->buildDashboardAnalytics($websites, $vpsModels, $kpis);
        $donuts = $this->buildDonutCharts($websites, $kpis);
        $seoSummary = $this->buildSeoSummary($websites);
        $incidentCorrelation = (new AiDiagnosisService)->getCachedIncidentCorrelation();

        return view('dashboard.index', compact(
            'kpis',
            'lastCheckedAt',
            'vpsServers',
            'latestLogs',
            'dashboardAnalytics',
            'donuts',
            'seoSummary',
            'incidentCorrelation'
        ));
    }

    /**
     * @param  Collection<int, Website>  $websites
     * @return array{total: int, audited: int, healthy: int, indexed: int, blocked: int, deindexed: int}
     */
    protected function buildSeoSummary(Collection $websites): array
    {
        return [
            'total' => $websites->count(),
            'audited' => $websites->whereNotNull('seo_checked_at')->count(),
            'healthy' => $websites->filter(function (Website $w): bool {
                $metaLower = strtolower((string) $w->meta_robots);
                $hasNoindex = str_contains($metaLower, 'noindex') || preg_match('/\bnone\b/', $metaLower) === 1;

                return $w->seo_checked_at !== null
                    && $w->robots_txt_allowed !== false
                    && ! $hasNoindex
                    && $w->canonical_status !== 'mismatch'
                    && $w->google_index_status !== 'deindexed';
            })->count(),
            'indexed' => $websites->where('google_index_status', 'indexed')->count(),
            'blocked' => $websites->filter(function (Website $w): bool {
                $metaLower = strtolower((string) $w->meta_robots);
                $hasNoindex = str_contains($metaLower, 'noindex') || preg_match('/\bnone\b/', $metaLower) === 1;

                return $w->robots_txt_allowed === false
                    || $hasNoindex
                    || $w->canonical_status === 'mismatch';
            })->count(),
            'deindexed' => $websites->where('google_index_status', 'deindexed')->count(),
        ];
    }

    /**
     * @param  Collection<int, Website>  $websites
     * @param  array<string, mixed>  $kpis
     * @return array<string, array<int, array{label: string, count: int, color: string}>>
     */
    protected function buildDonutCharts(Collection $websites, array $kpis): array
    {
        $web = ['online' => 0, 'redirect' => 0, 'down' => 0, 'login_failed' => 0, 'pending' => 0];
        foreach ($websites as $website) {
            if ($website->live_status === 'redirect') {
                $web['redirect']++;
            } elseif ($website->live_status === 'down') {
                $web['down']++;
            } elseif ($website->check_category === 'live_and_system' && $website->login_status === 'failed') {
                $web['login_failed']++;
            } elseif ($website->live_status === 'online') {
                $web['online']++;
            } else {
                $web['pending']++;
            }
        }

        $incidents = ErrorLog::query()
            ->where('status', 'unresolved')
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return [
            'website' => [
                ['label' => 'Online', 'count' => $web['online'], 'color' => '#34d399'],
                ['label' => 'Down', 'count' => $web['down'], 'color' => '#ff6b4a'],
                ['label' => 'Redirect', 'count' => $web['redirect'], 'color' => '#ff9f43'],
                ['label' => 'Login Gagal', 'count' => $web['login_failed'], 'color' => '#c084fc'],
                ['label' => 'Menunggu Cek', 'count' => $web['pending'], 'color' => '#cbd5e1'],
            ],
            'vps' => [
                ['label' => 'Aman', 'count' => (int) $kpis['healthy_vps'], 'color' => '#34d399'],
                ['label' => 'Warning', 'count' => max(0, (int) $kpis['warning_vps'] - (int) $kpis['critical_vps']), 'color' => '#fbbf24'],
                ['label' => 'Penuh / Kritis', 'count' => (int) $kpis['critical_vps'], 'color' => '#ff6b4a'],
                ['label' => 'Menunggu Cek', 'count' => (int) $kpis['pending_vps'], 'color' => '#cbd5e1'],
            ],
            'incident' => [
                ['label' => 'Website Down', 'count' => (int) ($incidents['website_down'] ?? 0), 'color' => '#ff6b4a'],
                ['label' => 'Redirect Asing', 'count' => (int) ($incidents['redirect_detected'] ?? 0), 'color' => '#ff9f43'],
                ['label' => 'Login Gagal', 'count' => (int) ($incidents['login_failed'] ?? 0), 'color' => '#c084fc'],
                ['label' => 'VPS Penuh', 'count' => (int) ($incidents['vps_resource_full'] ?? 0), 'color' => '#fbbf24'],
            ],
        ];
    }

    /**
     * @param  Collection<int, Website>  $websites
     * @param  Collection<int, VpsServer>  $vpsModels
     * @param  array<string, mixed>  $kpis
     * @return array<string, mixed>
     */
    protected function buildDashboardAnalytics(Collection $websites, Collection $vpsModels, array $kpis): array
    {
        $unresolvedByTarget = ErrorLog::query()
            ->where('status', 'unresolved')
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (ErrorLog $log): string => $log->target_type.':'.$log->target_id)
            ->keyBy(fn (ErrorLog $log): string => $log->target_type.':'.$log->target_id);

        $allWebItems = $websites
            ->map(fn (Website $website): array => $this->mapWebsiteAnalyticsItem(
                $website,
                $unresolvedByTarget->get('website:'.$website->id)
            ))
            ->values();

        $onlineWebItems = $allWebItems
            ->where('is_online', true)
            ->values();

        $problemWebItems = $allWebItems
            ->where('is_problematic', true)
            ->values();

        $warningVpsItems = $vpsModels
            ->filter(fn (VpsServer $vps): bool => in_array($vps->status, ['warning', 'penuh'], true))
            ->map(fn (VpsServer $vps): array => $this->mapVpsAnalyticsItem(
                $vps,
                $unresolvedByTarget->get('vps:'.$vps->id)
            ))
            ->values();

        return [
            'bars' => [
                [
                    'key' => 'total_websites',
                    'label' => 'Total Website',
                    'short_label' => 'Total Web',
                    'count' => (int) $kpis['total_websites'],
                    'subtitle' => 'Target aktif dipantau',
                    'tone' => 'accent',
                    'color' => '#3ec1bd',
                    'color_soft' => '#b3ebe8',
                ],
                [
                    'key' => 'online_websites',
                    'label' => 'Website Online',
                    'short_label' => 'Online',
                    'count' => (int) $kpis['online_websites'],
                    'subtitle' => MonitorFormat::percentageId($kpis['online_percentage']).'% Normal',
                    'tone' => 'ok',
                    'color' => '#34d399',
                    'color_soft' => '#b5f2d9',
                ],
                [
                    'key' => 'problem_websites',
                    'label' => 'Website Bermasalah',
                    'short_label' => 'Bermasalah',
                    'count' => (int) $kpis['problem_websites'],
                    'subtitle' => MonitorFormat::problemBreakdown($kpis),
                    'tone' => 'danger',
                    'color' => '#ff6b4a',
                    'color_soft' => '#ffc2b5',
                ],
                [
                    'key' => 'warning_vps',
                    'label' => 'Server VPS Warning',
                    'short_label' => 'VPS Warning',
                    'count' => (int) $kpis['warning_vps'],
                    'subtitle' => 'dari '.$kpis['total_vps'].' server aktif',
                    'tone' => 'warn',
                    'color' => '#fbbf24',
                    'color_soft' => '#fde8a8',
                ],
            ],
            'targets' => [
                'total_websites' => $allWebItems->all(),
                'online_websites' => $onlineWebItems->all(),
                'problem_websites' => $problemWebItems->all(),
                'warning_vps' => $warningVpsItems->all(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapWebsiteAnalyticsItem(Website $website, ?ErrorLog $errorLog): array
    {
        $domain = parse_url($website->url, PHP_URL_HOST) ?: $website->url;
        $isProblematic = $website->isProblematic();
        $isOnline = $website->live_status === 'online' && ! $isProblematic;

        if ($website->live_status === 'redirect') {
            $statusLabel = 'Terdeteksi Redirect';
            $statusTone = 'tone-danger';
            $reason = $website->redirect_target_url
                ? 'Halaman utama dialihkan ke URL asing: '.$website->redirect_target_url.'.'
                : 'Terdeteksi pengalihan HTTP menuju domain di luar target utama.';
            $fallbackAdvice = "Langkah Perbaikan Disarankan:\n1. Periksa file .htaccess atau blok server Nginx untuk aturan redirect mencurigakan.\n2. Audit plugin/tema CMS terbaru dan pindai file index/config dari skrip injeksi.\n3. Pastikan konfigurasi DNS dan SSL tidak mengarah ke domain eksternal.";
        } elseif ($website->live_status === 'down') {
            $code = $website->http_status ? 'HTTP '.$website->http_status : 'Timeout / Tidak Dapat Dijangkau';
            $statusLabel = 'Down'.($website->http_status ? ' ('.$website->http_status.')' : '');
            $statusTone = 'tone-danger';
            $reason = 'Website tidak dapat diakses ('.$code.'). Layanan web atau aplikasi gagal merespons permintaan.';
            $fallbackAdvice = "Langkah Perbaikan Disarankan:\n1. Cek status web server (Nginx/Apache) dan service PHP-FPM/Node.js pada server host.\n2. Periksa log error aplikasi dan log web server untuk mendeteksi fatal error atau crash.\n3. Validasi masa berlaku SSL serta ketersediaan koneksi jaringan/firewall port 80 & 443.";
        } elseif ($website->check_category === 'live_and_system' && $website->login_status === 'failed') {
            $statusLabel = 'Login Gagal';
            $statusTone = 'tone-danger';
            $reason = 'Halaman utama aktif, namun simulasi login pada endpoint sistem gagal memverifikasi autentikasi.';
            $fallbackAdvice = "Langkah Perbaikan Disarankan:\n1. Uji endpoint login secara langsung dan periksa log backend/API autentikasi.\n2. Pastikan koneksi database, session/cookie, dan token CSRF berjalan normal.\n3. Verifikasi kredensial akun simulasi (dummy) di menu Manajemen Website masih valid.";
        } elseif ($isOnline) {
            $latency = $website->response_time_ms !== null
                ? MonitorFormat::responseTime($website->response_time_ms)
                : 'normal';
            $statusLabel = 'Online ('.($website->http_status ?: 200).' OK)';
            $statusTone = 'tone-ok';
            $reason = 'Website merespons normal dengan status HTTP '.($website->http_status ?: 200).' dan waktu respons '.$latency.'.';
            $fallbackAdvice = "Saran Pemeliharaan:\n• Target dalam kondisi sehat. Pertahankan pemantauan otomatis setiap {$website->check_interval_minutes} menit dan pantau tren latency agar tetap stabil.";
        } else {
            $statusLabel = 'Menunggu Cek';
            $statusTone = 'tone-neutral';
            $reason = 'Target baru ditambahkan dan belum memiliki hasil pengecekan awal.';
            $fallbackAdvice = "Saran Tindakan:\n• Klik tombol \"Cek Semua Sekarang\" di pojok kanan atas untuk menjalankan pemeriksaan awal dan mendapatkan status kesehatan target.";
        }

        return [
            'key' => 'website-'.$website->id,
            'id' => $website->id,
            'target_type' => 'website',
            'name' => $website->name,
            'subtitle' => $domain,
            'is_online' => $isOnline,
            'is_problematic' => $isProblematic,
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'problem_reason' => $reason,
            'detail_url' => $errorLog
                ? route('logs.index', ['inspect' => $errorLog->id])
                : route('websites.index', ['search' => $website->name]),
            'detail_cta' => $errorLog ? 'Lihat Detail Debug' : 'Buka Manajemen Website',
            'error_log_id' => $errorLog?->id,
            'ai_summary' => $errorLog?->ai_summary,
            'fallback_ai_advice' => $fallbackAdvice,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapVpsAnalyticsItem(VpsServer $vps, ?ErrorLog $errorLog): array
    {
        $cpu = MonitorFormat::percentageId($vps->cpu_usage);
        $ram = MonitorFormat::ramUsageLabel($vps->ram_usage, $vps->ram_total_gb, $vps->ram_used_gb);
        $disk = MonitorFormat::storageUsageLabel($vps->disk_usage, $vps->disk_total_gb, $vps->disk_used_gb);
        $isCritical = $vps->status === 'penuh';

        $highMetrics = [];
        if ((float) $vps->cpu_usage >= $vps->threshold_percent) {
            $highMetrics[] = "CPU {$cpu}%";
        }
        if ((float) $vps->ram_usage >= $vps->threshold_percent) {
            $highMetrics[] = "RAM {$ram}";
        }
        if ((float) $vps->disk_usage >= $vps->threshold_percent) {
            $highMetrics[] = "Disk {$disk}";
        }

        $reason = count($highMetrics) > 0
            ? 'Pemakaian sumber daya melewati ambang '.$vps->threshold_percent.'%: '.implode(', ', $highMetrics).' (CPU '.$cpu.'%, RAM '.$ram.', Disk '.$disk.').'
            : 'Status server '.$vps->status.' pada alamat IP '.$vps->ip_address.' (CPU '.$cpu.'%, RAM '.$ram.', Disk '.$disk.').';

        $adviceParts = [];
        if ((float) $vps->cpu_usage >= $vps->threshold_percent) {
            $adviceParts[] = 'Periksa proses dengan beban CPU tertinggi menggunakan `htop` atau `top`, lalu optimalkan worker/query yang berat.';
        }
        if ((float) $vps->ram_usage >= $vps->threshold_percent) {
            $adviceParts[] = 'Audit penggunaan memori (`free -m`), batasi worker PHP-FPM/Node, atau aktifkan swap/upgrade RAM jika beban terus meningkat.';
        }
        if ((float) $vps->disk_usage >= $vps->threshold_percent) {
            $adviceParts[] = 'Bersihkan log lama, file cache/tmp, dan backup kadaluarsa (`df -h` & `du -sh /*`) sebelum ruang disk penuh.';
        }
        if (count($adviceParts) === 0) {
            $adviceParts[] = 'Periksa konektivitas endpoint agent monitoring VPS serta pantau grafik tren CPU, RAM, dan Disk di halaman Server VPS.';
        }

        $fallbackAdvice = "Rekomendasi Penanganan Server VPS:\n".implode("\n", array_map(
            fn (string $line, int $idx): string => ($idx + 1).'. '.$line,
            $adviceParts,
            array_keys($adviceParts)
        ));

        return [
            'key' => 'vps-'.$vps->id,
            'id' => $vps->id,
            'target_type' => 'vps',
            'name' => $vps->name,
            'subtitle' => $vps->ip_address,
            'is_online' => false,
            'is_problematic' => true,
            'status_label' => $isCritical ? 'Penuh / Kritis' : 'Peringatan (Warning)',
            'status_tone' => $isCritical ? 'tone-danger' : 'tone-warn',
            'problem_reason' => $reason,
            'detail_url' => route('vps.index', ['inspect' => $vps->id]),
            'detail_cta' => 'Lihat Kurva & Detail VPS',
            'error_log_id' => $errorLog?->id,
            'ai_summary' => $errorLog?->ai_summary,
            'fallback_ai_advice' => $fallbackAdvice,
        ];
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

    public function correlate(Request $request, AiDiagnosisService $aiDiagnosisService): JsonResponse
    {
        $forceRefresh = $request->boolean('force', true);
        $result = $aiDiagnosisService->correlateActiveIncidents($forceRefresh);

        return response()->json($result, $result['success'] ? 200 : 422);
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
