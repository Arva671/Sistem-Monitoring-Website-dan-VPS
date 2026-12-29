<?php

namespace App\Services;

use App\Models\AlertHistory;
use App\Models\ErrorLog;
use App\Models\VpsServer;
use App\Models\Website;
use App\Models\WhatsappSetting;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

class FonnteService
{
    private const MONTHS_ID = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    /**
     * Format timestamp in formal Indonesian WIB notation (e.g. "07 Des 2026, 14:25 WIB").
     */
    public function formatWibTimestamp(?Carbon $timestamp = null): string
    {
        $dt = ($timestamp ?? now())->copy()->timezone('Asia/Jakarta');
        $month = self::MONTHS_ID[(int) $dt->format('n')] ?? $dt->format('M');

        return sprintf('%s %s %s, %s WIB', $dt->format('d'), $month, $dt->format('Y'), $dt->format('H:i'));
    }

    /**
     * Build the exact PT Ardata Media WhatsApp incident alert message.
     */
    public function buildIncidentMessage(ErrorLog $log, ?string $extraUsageSummary = null): string
    {
        $occurredWib = $this->formatWibTimestamp($log->last_occurred_at ?? $log->occurred_at);
        $lines = ['[PERINGATAN SISTEM — PT ARDATA MEDIA]', ''];

        switch ($log->category) {
            case 'redirect_detected':
                $lines[] = 'Status: Terdeteksi Redirect ke URL Asing';
                $lines[] = 'Target: '.($log->initial_url ?: $log->target_name);
                $lines[] = 'Kode HTTP: '.($log->http_code ?: '302 Found');
                $lines[] = 'Dialihkan ke: '.($log->redirect_url ?: '-');
                break;

            case 'login_failed':
                $lines[] = 'Status: Simulasi Login Gagal';
                $lines[] = 'Target: '.($log->initial_url ?: $log->target_name);
                $lines[] = 'Kode HTTP: '.($log->http_code ?: 'Koneksi Gagal');
                break;

            case 'vps_resource_full':
                $lines[] = 'Status: Penggunaan sumber daya melewati ambang batas';
                $lines[] = 'Target: '.$log->target_name;
                if ($extraUsageSummary) {
                    $lines[] = 'Penggunaan: '.$extraUsageSummary;
                }
                break;

            case 'content_defaced':
                $lines[] = 'Status: Indikasi Defacement / Konten Ilegal (Deteksi AI)';
                $lines[] = 'Target: '.($log->initial_url ?: $log->target_name);
                $lines[] = 'Kode HTTP: '.($log->http_code ?: '200 OK (Defaced)');
                break;

            case 'website_down':
            default:
                $lines[] = 'Status: Website tidak dapat diakses';
                $lines[] = 'Target: '.($log->initial_url ?: $log->target_name);
                $lines[] = 'Kode HTTP: '.($log->http_code ?: 'Timeout / Unreachable');
                break;
        }

        if (($log->occurrence_count ?? 1) > 1) {
            $lines[] = 'Frekuensi Deteksi: '.$log->occurrence_count.'x berturut-turut';
        }

        $lines[] = 'Waktu Kejadian: '.$occurredWib;

        if (is_string($log->ai_summary) && trim($log->ai_summary) !== '') {
            $aiSnippet = (new AiDiagnosisService)->formatForWhatsapp($log->ai_summary);
            if ($aiSnippet !== null) {
                $lines[] = '';
                $lines[] = 'Analisa AI:';
                $lines[] = $aiSnippet;
            }
        }

        $lines[] = '';
        $lines[] = 'Mohon segera periksa menu Log Error & Debug di Ardata Monitor untuk penanganan lebih lanjut.';

        return implode("\n", $lines);
    }

    /**
     * Build a recovery notification message when a previously failing target recovers.
     */
    public function buildRecoveryMessage(
        string $targetType,
        string $targetName,
        ?string $summary = null,
        ?Carbon $recoveredAt = null
    ): string {
        $label = $targetType === 'vps' ? 'Server VPS kembali normal' : 'Website kembali online & normal';
        $lines = [
            '[PEMULIHAN SISTEM — PT ARDATA MEDIA]',
            '',
            'Status: '.$label,
            'Target: '.$targetName,
        ];

        if ($summary !== null && $summary !== '') {
            $lines[] = 'Detail: '.$summary;
        }

        $lines[] = 'Waktu Pulih: '.$this->formatWibTimestamp($recoveredAt ?? now());
        $lines[] = '';
        $lines[] = 'Insiden terkait telah ditandai selesai secara otomatis oleh Ardata Monitor.';

        return implode("\n", $lines);
    }

    /**
     * Determine whether the anti-spam cooldown window has elapsed for a target's incident alerts.
     */
    public function isCooldownElapsed(string $targetType, int $targetId, int $cooldownMinutes): bool
    {
        if ($cooldownMinutes <= 0) {
            return true;
        }

        $latestSent = AlertHistory::query()
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('alert_type', 'incident')
            ->where('is_success', true)
            ->latest('sent_at')
            ->first();

        if (! $latestSent || ! $latestSent->sent_at) {
            return true;
        }

        return $latestSent->sent_at->copy()->addMinutes($cooldownMinutes)->lte(now());
    }

    /**
     * Dispatch an automated WhatsApp incident alert via Fonnte if active & triggered.
     *
     * @return array{sent: bool, reason: string}
     */
    public function sendIncidentAlert(
        ErrorLog $log,
        ?string $extraUsageSummary = null,
        bool $respectCooldown = true
    ): array {
        $setting = WhatsappSetting::current();

        $token = $setting->safeFonnteToken();
        if ($token === '' || empty($setting->target_recipient)) {
            return ['sent' => false, 'reason' => 'Token Fonnte atau tujuan penerima belum dikonfigurasi.'];
        }

        $triggerEnabled = match ($log->category) {
            'website_down', 'content_defaced' => $setting->trigger_website_down,
            'redirect_detected' => $setting->trigger_redirect,
            'login_failed' => $setting->trigger_login_failed,
            'vps_resource_full' => $setting->trigger_vps_full,
            default => true,
        };

        if (! $triggerEnabled) {
            return ['sent' => false, 'reason' => 'Pemicu kategori insiden ini dinonaktifkan.'];
        }

        if ($respectCooldown && $log->target_id !== null) {
            $cooldown = max(1, (int) ($setting->alert_cooldown_minutes ?? 60));
            if (! $this->isCooldownElapsed((string) $log->target_type, (int) $log->target_id, $cooldown)) {
                return ['sent' => false, 'reason' => 'Notifikasi ditahan sementara oleh jeda anti-spam.'];
            }
        }

        $message = $this->buildIncidentMessage($log, $extraUsageSummary);
        $dispatch = $this->dispatchToFonnte(
            $token,
            $setting->target_recipient,
            $message,
            [
                'error_log_id' => $log->id,
                'target_type' => $log->target_type,
                'target_id' => $log->target_id,
                'target_name' => $log->target_name,
                'alert_type' => 'incident',
            ]
        );

        if ($dispatch['success']) {
            $log->update(['wa_sent' => true]);

            return ['sent' => true, 'reason' => 'Alert WhatsApp berhasil dikirim via Fonnte.'];
        }

        return ['sent' => false, 'reason' => $dispatch['message']];
    }

    /**
     * Dispatch a recovery notification when a target returns to healthy state.
     *
     * @return array{sent: bool, reason: string}
     */
    public function sendRecoveryAlert(
        string $targetType,
        int $targetId,
        string $targetName,
        ?string $summary = null
    ): array {
        $setting = WhatsappSetting::current();

        if (! ($setting->notify_on_recovery ?? true)) {
            return ['sent' => false, 'reason' => 'Notifikasi pemulihan nonaktif.'];
        }

        $token = $setting->safeFonnteToken();
        if ($token === '' || empty($setting->target_recipient)) {
            return ['sent' => false, 'reason' => 'Token Fonnte atau tujuan penerima belum dikonfigurasi.'];
        }

        $message = $this->buildRecoveryMessage($targetType, $targetName, $summary);
        $dispatch = $this->dispatchToFonnte(
            $token,
            $setting->target_recipient,
            $message,
            [
                'error_log_id' => null,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'target_name' => $targetName,
                'alert_type' => 'recovery',
            ]
        );

        return [
            'sent' => $dispatch['success'],
            'reason' => $dispatch['message'],
        ];
    }

    /**
     * Dispatch an urgent WhatsApp SEO Live Indexing alert via Fonnte when a URL drops
     * from indexed to de-indexed or suffers a critical indexing block (noindex / 404).
     *
     * @param  array<int, string>  $detailLines
     * @return array{sent: bool, reason: string}
     */
    public function sendSeoAlert(
        string $targetName,
        int $seoUrlId,
        string $statusHeading,
        array $detailLines = []
    ): array {
        $setting = WhatsappSetting::current();
        $token = $setting->safeFonnteToken();

        if (! ($setting->is_active ?? true)) {
            return ['sent' => false, 'reason' => 'Notifikasi WhatsApp Fonnte sedang dinonaktifkan.'];
        }

        if (! ($setting->trigger_website_down ?? false)) {
            return ['sent' => false, 'reason' => 'Pemicu notifikasi error website sedang dinonaktifkan.'];
        }

        if ($token === '' || empty($setting->target_recipient)) {
            return ['sent' => false, 'reason' => 'Token Fonnte atau tujuan penerima belum dikonfigurasi.'];
        }

        $cooldown = max(1, (int) ($setting->alert_cooldown_minutes ?? 60));
        if (! $this->isCooldownElapsed('seo', $seoUrlId, $cooldown)) {
            return ['sent' => false, 'reason' => 'Notifikasi SEO ditahan sementara oleh jeda anti-spam.'];
        }

        $lines = [
            '[PERINGATAN LIVE INDEXING SEO — PT ARDATA MEDIA]',
            '',
            'Status: '.$statusHeading,
            'Target: '.$targetName,
        ];

        foreach ($detailLines as $detail) {
            $clean = trim($detail);
            if ($clean !== '') {
                $lines[] = $clean;
            }
        }

        $lines[] = 'Waktu Deteksi: '.$this->formatWibTimestamp(now());
        $lines[] = '';
        $lines[] = 'Mohon segera periksa menu Live Indexing SEO di Ardata Monitor.';

        $message = implode("\n", $lines);
        $dispatch = $this->dispatchToFonnte(
            $token,
            $setting->target_recipient,
            $message,
            [
                'error_log_id' => null,
                'target_type' => 'seo',
                'target_id' => $seoUrlId,
                'target_name' => $targetName,
                'alert_type' => 'incident',
            ]
        );

        return [
            'sent' => $dispatch['success'],
            'reason' => $dispatch['message'],
        ];
    }

    /**
     * Build a consolidated 3-hour error recap message for PT Ardata Media.
     *
     * @param  Collection<int, ErrorLog>  $logs
     */
    public function buildRecapMessage(Collection $logs, Carbon $windowStart, Carbon $windowEnd, int $hours = 3): string
    {
        $startWib = $this->formatWibTimestamp($windowStart);
        $endTimeWib = $windowEnd->copy()->timezone('Asia/Jakarta')->format('H:i').' WIB';

        $unresolvedCount = $logs->where('status', 'unresolved')->count();
        $resolvedCount = $logs->where('status', 'resolved')->count();

        $lines = [
            sprintf('[REKAP ERROR %d JAM — PT ARDATA MEDIA]', $hours),
            '',
            sprintf('Periode: %s – %s', $startWib, $endTimeWib),
            sprintf('Total Insiden: %d (%d aktif, %d sudah pulih)', $logs->count(), $unresolvedCount, $resolvedCount),
            '',
            'Daftar Error:',
        ];

        $maxItems = 15;
        $displayed = $logs->take($maxItems);

        foreach ($displayed->values() as $idx => $log) {
            $categoryLabel = match ($log->category) {
                'redirect_detected' => 'Redirect Asing',
                'login_failed' => 'Login Gagal',
                'indexing_blocked' => 'Indexing Diblokir',
                'seo_deindexed' => 'URL De-Index Google',
                'content_defaced' => 'Defacement / Spam AI',
                'vps_resource_full' => 'VPS Resource',
                default => 'Website Down',
            };

            $statusLabel = $log->status === 'resolved' ? 'Pulih' : 'Aktif';
            $target = $log->target_name ?: ($log->initial_url ?: 'Target #'.$log->target_id);
            $codePart = $log->http_code && $log->http_code !== 'N/A' ? ' | '.$log->http_code : '';
            $freqPart = ($log->occurrence_count ?? 1) > 1 ? ' | '.$log->occurrence_count.'x' : '';
            $timeWib = ($log->last_occurred_at ?? $log->occurred_at)?->copy()->timezone('Asia/Jakarta')->format('H:i');

            $lines[] = sprintf(
                '%d. [%s - %s] %s%s%s (%s WIB)',
                $idx + 1,
                $categoryLabel,
                $statusLabel,
                $target,
                $codePart,
                $freqPart,
                $timeWib ?: '-'
            );
        }

        if ($logs->count() > $maxItems) {
            $lines[] = sprintf('...dan %d insiden lainnya.', $logs->count() - $maxItems);
        }

        if ($unresolvedCount >= 2) {
            $correlation = (new AiDiagnosisService)->getCachedIncidentCorrelation();
            if (($correlation['has_correlation'] ?? false) && ! empty($correlation['root_cause'])) {
                $lines[] = '';
                $lines[] = 'Analisa Korelasi AI: '.($correlation['title'] ?? 'Insiden Serentak');
                $lines[] = (string) $correlation['root_cause'];
            }
        }

        $lines[] = '';
        $lines[] = 'Mohon periksa menu Log Error & Debug di Ardata Monitor untuk detail lengkap dan penanganan.';

        return implode("\n", $lines);
    }

    /**
     * Collect errors from the last N hours and send one consolidated WhatsApp recap via Fonnte.
     *
     * @return array{sent: bool, count: int, reason: string}
     */
    public function sendErrorRecap(int $hours = 3): array
    {
        $setting = WhatsappSetting::current();
        $token = $setting->safeFonnteToken();

        if ($token === '' || empty($setting->target_recipient)) {
            return [
                'sent' => false,
                'count' => 0,
                'reason' => 'Token Fonnte atau tujuan penerima belum dikonfigurasi.',
            ];
        }

        $hours = max(1, $hours);
        $windowEnd = now();
        $windowStart = $windowEnd->copy()->subHours($hours);

        $enabledCategories = [];
        if ($setting->trigger_website_down) {
            $enabledCategories[] = 'website_down';
            $enabledCategories[] = 'content_defaced';
        }
        if ($setting->trigger_redirect) {
            $enabledCategories[] = 'redirect_detected';
        }
        if ($setting->trigger_login_failed) {
            $enabledCategories[] = 'login_failed';
        }
        if ($setting->trigger_vps_full) {
            $enabledCategories[] = 'vps_resource_full';
        }

        if ($enabledCategories === []) {
            return [
                'sent' => false,
                'count' => 0,
                'reason' => 'Semua pemicu kategori notifikasi sedang dinonaktifkan.',
            ];
        }

        $maintenanceWebsiteIds = Website::query()->where('is_maintenance', true)->pluck('id')->all();
        $maintenanceVpsIds = VpsServer::query()->where('is_maintenance', true)->pluck('id')->all();

        $logs = ErrorLog::query()
            ->whereIn('category', $enabledCategories)
            ->where(function ($query) use ($windowStart): void {
                $query->where('last_occurred_at', '>=', $windowStart)
                    ->orWhere('occurred_at', '>=', $windowStart);
            })
            ->orderByRaw("CASE WHEN status = 'unresolved' THEN 0 ELSE 1 END")
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('id')
            ->get()
            ->reject(function (ErrorLog $log) use ($maintenanceWebsiteIds, $maintenanceVpsIds): bool {
                if ($log->target_type === 'website' && in_array($log->target_id, $maintenanceWebsiteIds, true)) {
                    return true;
                }
                if ($log->target_type === 'vps' && in_array($log->target_id, $maintenanceVpsIds, true)) {
                    return true;
                }

                return false;
            })
            ->values();

        if ($logs->isEmpty()) {
            return [
                'sent' => false,
                'count' => 0,
                'reason' => sprintf('Tidak ada error dalam %d jam terakhir. Rekap WhatsApp tidak dikirim.', $hours),
            ];
        }

        $message = $this->buildRecapMessage($logs, $windowStart, $windowEnd, $hours);
        $dispatch = $this->dispatchToFonnte(
            $token,
            $setting->target_recipient,
            $message,
            [
                'error_log_id' => null,
                'target_type' => 'system',
                'target_id' => null,
                'target_name' => sprintf('Rekap Error %d Jam', $hours),
                'alert_type' => 'recap',
            ]
        );

        if ($dispatch['success']) {
            ErrorLog::query()
                ->whereIn('id', $logs->pluck('id'))
                ->update(['wa_sent' => true]);

            return [
                'sent' => true,
                'count' => $logs->count(),
                'reason' => sprintf('Rekap %d error (%d jam terakhir) berhasil dikirim ke %s.', $logs->count(), $hours, $setting->target_recipient),
            ];
        }

        return [
            'sent' => false,
            'count' => $logs->count(),
            'reason' => $dispatch['message'],
        ];
    }

    /**
     * Build daily published articles recap message from internal.ardata.co.id.
     *
     * @param  array<int, array<string, mixed>>  $articles
     */
    public function buildDailyArticlesMessage(array $articles, string $date): string
    {
        $dt = Carbon::parse($date, 'Asia/Jakarta');
        $month = self::MONTHS_ID[(int) $dt->format('n')] ?? $dt->format('M');
        $dateLabel = sprintf('%s %s %s', $dt->format('d'), $month, $dt->format('Y'));

        $finished = array_values(array_filter(
            $articles,
            static fn (array $a): bool => ($a['result_status'] ?? '') === 'SELESAI' && ! empty($a['result_url'])
        ));

        $lines = [
            '[REKAP ARTIKEL TERBARU — PT ARDATA MEDIA]',
            sprintf('Tanggal: %s (Jam 21:00 WIB)', $dateLabel),
            sprintf('Total Artikel Terbit: %d artikel', count($finished)),
            '',
        ];

        $limit = 35;
        foreach (array_slice($finished, 0, $limit) as $idx => $item) {
            $lines[] = sprintf('%d. *%s* (%s)', $idx + 1, $item['post_at'], $item['pic_name']);
            $lines[] = '   '.$item['topic'];
            $lines[] = '   '.$item['result_url'];
        }
        if (count($finished) > $limit) {
            $lines[] = '';
            $lines[] = sprintf('...dan %d artikel lainnya. Cek lengkapnya di Ardata Monitor → Artikel Terbaru.', count($finished) - $limit);
        }

        $lines[] = '';
        $lines[] = 'Silakan cek status index di Ardata Monitor atau lakukan Request Indexing di GSC untuk artikel yang belum terindeks.';

        return implode("\n", $lines);
    }

    /**
     * Check whether the scheduled 21:00 WIB daily article recap for a specific date has already been sent.
     */
    public function hasScheduledArticlesRecapBeenSent(string $date): bool
    {
        $windowStartUtc = Carbon::parse($date.' 21:00:00', 'Asia/Jakarta')->utc();

        return AlertHistory::query()
            ->where('target_type', 'system')
            ->where('target_name', 'Rekap Artikel Terbaru '.$date)
            ->where('alert_type', 'recap')
            ->where('is_success', true)
            ->where('sent_at', '>=', $windowStartUtc)
            ->exists();
    }

    /**
     * Run scheduled 21:00 WIB article recap with idempotency protection and automatic next-morning
     * catch-up when external cron runners (e.g. GitHub Actions) execute past midnight WIB.
     *
     * @return array{ok: bool, sent: bool, count: int, synced_urls: int, message: string}
     */
    public function sendScheduledArticlesRecap(bool $allowTodayBefore21 = false, ?Carbon $referenceTime = null): array
    {
        $nowWib = ($referenceTime ?? now())->copy()->timezone('Asia/Jakarta');
        $today = $nowWib->toDateString();

        if ($nowWib->hour >= 21) {
            if ($this->hasScheduledArticlesRecapBeenSent($today)) {
                return [
                    'ok' => true,
                    'sent' => false,
                    'count' => 0,
                    'synced_urls' => 0,
                    'message' => sprintf('Rekap artikel %s (jadwal 21:00 WIB) sudah terkirim sebelumnya.', $today),
                ];
            }

            return $this->sendDailyArticlesRecap($today);
        }

        if ($nowWib->hour < 12) {
            $yesterday = $nowWib->copy()->subDay()->toDateString();
            if (! $this->hasScheduledArticlesRecapBeenSent($yesterday)) {
                return $this->sendDailyArticlesRecap($yesterday);
            }
        }

        if ($allowTodayBefore21) {
            return $this->sendDailyArticlesRecap($today);
        }

        return [
            'ok' => true,
            'sent' => false,
            'count' => 0,
            'synced_urls' => 0,
            'message' => 'Belum memasuki jadwal rekap artikel pukul 21:00 WIB.',
        ];
    }

    /**
     * Fetch today's published articles from internal.ardata.co.id, sync finished URLs, and send WA recap.
     *
     * @return array{ok: bool, sent: bool, count: int, synced_urls: int, message: string}
     */
    public function sendDailyArticlesRecap(?string $date = null): array
    {
        $targetDate = $date ?: now()->timezone('Asia/Jakarta')->toDateString();
        $setting = WhatsappSetting::current();
        $token = $setting->safeFonnteToken();

        if (! $setting->is_active || empty($token) || empty($setting->target_recipient)) {
            return [
                'ok' => false,
                'sent' => false,
                'count' => 0,
                'synced_urls' => 0,
                'message' => 'Token Fonnte atau Target WhatsApp (Nomor / ID Grup) belum dikonfigurasi.',
            ];
        }

        $articleService = app(InternalArticleService::class);
        $fetched = $articleService->fetchArticles($targetDate, null, 7);
        if (! $fetched['ok']) {
            return [
                'ok' => false,
                'sent' => false,
                'count' => 0,
                'synced_urls' => 0,
                'message' => $fetched['error'] ?: 'Gagal mengambil data artikel dari internal.ardata.co.id.',
            ];
        }

        $articles = $fetched['articles'];
        $synced = $articleService->syncFinishedUrlsToSeoProperties($articles);
        $finishedCount = count(array_filter(
            $articles,
            static fn (array $a): bool => ($a['result_status'] ?? '') === 'SELESAI' && ! empty($a['result_url'])
        ));

        if ($finishedCount === 0) {
            return [
                'ok' => true,
                'sent' => false,
                'count' => 0,
                'synced_urls' => $synced,
                'message' => sprintf('Belum ada artikel yang sudah dipublish pada %s. Rekap WA tidak dikirim.', $targetDate),
            ];
        }

        $message = $this->buildDailyArticlesMessage($articles, $targetDate);
        $dispatch = $this->dispatchToFonnte(
            $token,
            $setting->target_recipient,
            $message,
            [
                'error_log_id' => null,
                'target_type' => 'system',
                'target_id' => null,
                'target_name' => 'Rekap Artikel Terbaru '.$targetDate,
                'alert_type' => 'recap',
            ]
        );

        if ($dispatch['success']) {
            return [
                'ok' => true,
                'sent' => true,
                'count' => $finishedCount,
                'synced_urls' => $synced,
                'message' => sprintf(
                    'Rekap %d artikel terbit (%s) berhasil dikirim ke %s (%d URL baru disinkronkan).',
                    $finishedCount,
                    $targetDate,
                    $setting->target_recipient,
                    $synced
                ),
            ];
        }

        return [
            'ok' => false,
            'sent' => false,
            'count' => $finishedCount,
            'synced_urls' => $synced,
            'message' => $dispatch['message'],
        ];
    }

    /**
     * Send a test message using either explicitly provided credentials or saved settings.
     *
     * @return array{success: bool, status_code: int, message: string, details?: mixed}
     */
    public function sendTestMessage(?string $overrideToken = null, ?string $overrideRecipient = null): array
    {
        $setting = WhatsappSetting::current();
        $token = $overrideToken ?: $setting->safeFonnteToken();
        $recipient = $overrideRecipient ?: $setting->target_recipient;

        if (empty($token) || empty($recipient)) {
            return [
                'success' => false,
                'status_code' => 422,
                'message' => 'API Token Fonnte dan Nomor WhatsApp / ID Grup tujuan wajib diisi terlebih dahulu.',
            ];
        }

        $nowWib = $this->formatWibTimestamp(now());
        $message = implode("\n", [
            '[UJI COBA GATEWAY — PT ARDATA MEDIA]',
            '',
            'Status: Koneksi Integrasi Fonnte Berhasil',
            'Sistem: Ardata Monitor — Website & Server VPS',
            'Tujuan: '.$recipient,
            'Waktu Uji: '.$nowWib,
            '',
            'Pesan ini mengonfirmasi bahwa gateway alert otomatis siap mengirimkan notifikasi insiden ke tim IT.',
        ]);

        return $this->dispatchToFonnte($token, $recipient, $message, [
            'error_log_id' => null,
            'target_type' => 'system',
            'target_id' => null,
            'target_name' => 'Gateway Fonnte',
            'alert_type' => 'test',
        ]);
    }

    /**
     * Execute HTTP POST request against Fonnte Send API and persist alert history.
     *
     * @param  array<string, mixed>  $historyContext
     * @return array{success: bool, status_code: int, message: string, details?: mixed}
     */
    protected function dispatchToFonnte(
        string $token,
        string $recipient,
        string $message,
        array $historyContext = []
    ): array {
        $endpoint = (string) config('services.fonnte.endpoint', 'https://api.fonnte.com/send');

        try {
            $response = Http::connectTimeout(8)
                ->timeout(15)
                ->withoutVerifying()
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                ])
                ->retry(
                    [400, 1200],
                    static fn (Throwable $e): bool => $e instanceof ConnectionException
                        || ($e instanceof RequestException && in_array($e->response->status(), [502, 503, 504], true)),
                    throw: false
                )
                ->withHeaders([
                    'Authorization' => $token,
                ])
                ->asForm()
                ->post($endpoint, [
                    'target' => $recipient,
                    'message' => $message,
                    'countryCode' => '62',
                ]);

            $payload = $response->json();
            $statusFlag = is_array($payload) ? ($payload['status'] ?? false) : false;
            $fonnteOk = $response->successful() && in_array($statusFlag, [true, 1, 'true', '1'], true);

            if ($fonnteOk) {
                $okMessage = ($historyContext['alert_type'] ?? '') === 'test'
                    ? 'Pesan uji coba WhatsApp berhasil dikirim ke '.$recipient.' melalui Fonnte.'
                    : 'Pesan WhatsApp berhasil dikirim ke '.$recipient.' melalui Fonnte.';
                $this->recordHistory($historyContext, $recipient, $message, true, $response->status(), is_array($payload) ? $payload : null, null);

                return [
                    'success' => true,
                    'status_code' => 200,
                    'message' => $okMessage,
                    'details' => $payload,
                ];
            }

            $reason = is_array($payload) && isset($payload['reason'])
                ? (string) $payload['reason']
                : 'Respons gateway Fonnte menolak permintaan (HTTP '.$response->status().').';

            $errorMessage = 'Gagal mengirim WhatsApp via Fonnte: '.$reason;
            $this->recordHistory($historyContext, $recipient, $message, false, $response->status(), is_array($payload) ? $payload : null, $errorMessage);

            return [
                'success' => false,
                'status_code' => 422,
                'message' => $errorMessage,
                'details' => $payload,
            ];
        } catch (Throwable $e) {
            $errorMessage = 'Tidak dapat menghubungi endpoint Fonnte: '.$e->getMessage();
            $this->recordHistory($historyContext, $recipient, $message, false, null, null, $errorMessage);

            return [
                'success' => false,
                'status_code' => 502,
                'message' => $errorMessage,
            ];
        }
    }

    /**
     * Persist an audit record of the notification dispatch attempt.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>|null  $providerResponse
     */
    protected function recordHistory(
        array $context,
        string $recipient,
        string $message,
        bool $isSuccess,
        ?int $httpStatus,
        ?array $providerResponse,
        ?string $errorMessage
    ): void {
        if ($context === []) {
            return;
        }

        AlertHistory::query()->create([
            'error_log_id' => $context['error_log_id'] ?? null,
            'target_type' => (string) ($context['target_type'] ?? 'system'),
            'target_id' => $context['target_id'] ?? null,
            'target_name' => (string) ($context['target_name'] ?? 'System'),
            'alert_type' => (string) ($context['alert_type'] ?? 'incident'),
            'channel' => 'fonnte',
            'recipient' => $recipient,
            'message' => $message,
            'is_success' => $isSuccess,
            'http_status' => $httpStatus,
            'provider_response' => $providerResponse,
            'error_message' => $errorMessage,
            'sent_at' => now(),
        ]);
    }
}
