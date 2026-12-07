<?php

namespace App\Services;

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
        $occurredWib = $this->formatWibTimestamp($log->occurred_at);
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

        $lines[] = 'Waktu Kejadian: '.$occurredWib;
        $lines[] = '';
        $lines[] = 'Mohon segera periksa menu Log Error & Debug di Ardata Monitor untuk penanganan lebih lanjut.';

        return implode("\n", $lines);
    }

    /**
     * Dispatch an automated WhatsApp incident alert via Fonnte if active & triggered.
     *
     * @return array{sent: bool, reason: string}
     */
    public function sendIncidentAlert(ErrorLog $log, ?string $extraUsageSummary = null): array
    {
        $setting = WhatsappSetting::current();

        if (! $setting->is_active) {
            return ['sent' => false, 'reason' => 'Notifikasi otomatis WhatsApp sedang nonaktif.'];
        }

        if (empty($setting->fonnte_token) || empty($setting->target_recipient)) {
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

        $message = $this->buildIncidentMessage($log, $extraUsageSummary);
        $dispatch = $this->dispatchToFonnte($setting->fonnte_token, $setting->target_recipient, $message);

        if ($dispatch['success']) {
            $log->update(['wa_sent' => true]);

            return ['sent' => true, 'reason' => 'Alert WhatsApp berhasil dikirim via Fonnte.'];
        }

        return ['sent' => false, 'reason' => $dispatch['message']];
    }

    /**
     * Send a test message using either explicitly provided credentials or saved settings.
     *
     * @return array{success: bool, status_code: int, message: string, details?: mixed}
     */
    public function sendTestMessage(?string $overrideToken = null, ?string $overrideRecipient = null): array
    {
        $setting = WhatsappSetting::current();
        $token = $overrideToken ?: $setting->fonnte_token;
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

        return $this->dispatchToFonnte($token, $recipient, $message);
    }

    /**
     * Execute HTTP POST request against Fonnte Send API.
     *
     * @return array{success: bool, status_code: int, message: string, details?: mixed}
     */
    protected function dispatchToFonnte(string $token, string $recipient, string $message): array
    {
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
            $fonnteOk = $response->successful() && (
                (is_array($payload) && ($payload['status'] ?? false) === true)
            );

            if ($fonnteOk) {
                return [
                    'success' => true,
                    'status_code' => 200,
                    'message' => 'Pesan uji coba WhatsApp berhasil dikirim ke '.$recipient.' melalui Fonnte.',
                    'details' => $payload,
                ];
            }

            $reason = is_array($payload) && isset($payload['reason'])
                ? (string) $payload['reason']
                : 'Respons gateway Fonnte menolak permintaan (HTTP '.$response->status().').';

            return [
                'success' => false,
                'status_code' => 422,
                'message' => 'Gagal mengirim WhatsApp via Fonnte: '.$reason,
                'details' => $payload,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'status_code' => 502,
                'message' => 'Tidak dapat menghubungi endpoint Fonnte: '.$e->getMessage(),
            ];
        }
    }
}
