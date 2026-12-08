<?php

namespace App\Services;

use App\Models\AlertHistory;
use App\Models\ErrorLog;
use App\Models\WhatsappSetting;
use Carbon\Carbon;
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
            'website_down' => $setting->trigger_website_down,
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
            $response = Http::timeout(12)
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
                $okMessage = 'Pesan uji coba WhatsApp berhasil dikirim ke '.$recipient.' melalui Fonnte.';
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
