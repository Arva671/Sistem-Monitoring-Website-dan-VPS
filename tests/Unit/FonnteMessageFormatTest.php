<?php

namespace Tests\Unit;

use App\Models\ErrorLog;
use App\Services\FonnteService;
use Carbon\Carbon;
use Tests\TestCase;

class FonnteMessageFormatTest extends TestCase
{
    public function test_incident_and_recovery_messages_match_ardata_format(): void
    {
        $fonnte = new FonnteService;

        $redirectLog = new ErrorLog([
            'target_type' => 'website',
            'target_name' => 'ardatamedia.co.id',
            'category' => 'redirect_detected',
            'http_code' => '302 Found',
            'initial_url' => 'https://ardatamedia.co.id',
            'redirect_url' => 'https://domain-asing.xyz/promo',
            'occurrence_count' => 3,
            'occurred_at' => Carbon::parse('2026-12-07 14:25:00', 'Asia/Jakarta')->utc(),
            'last_occurred_at' => Carbon::parse('2026-12-07 14:35:00', 'Asia/Jakarta')->utc(),
        ]);

        $msg = $fonnte->buildIncidentMessage($redirectLog);
        $this->assertStringContainsString('[PERINGATAN SISTEM — PT ARDATA MEDIA]', $msg);
        $this->assertStringContainsString('Status: Terdeteksi Redirect ke URL Asing', $msg);
        $this->assertStringContainsString('Dialihkan ke: https://domain-asing.xyz/promo', $msg);
        $this->assertStringContainsString('Frekuensi Deteksi: 3x berturut-turut', $msg);
        $this->assertStringContainsString('07 Des 2026, 14:35 WIB', $msg);

        $recovery = $fonnte->buildRecoveryMessage(
            'vps',
            'VPS-Client-Web-02',
            'CPU 34% • RAM 55% • Disk 62%',
            Carbon::parse('2026-12-07 15:00:00', 'Asia/Jakarta')
        );
        $this->assertStringContainsString('[PEMULIHAN SISTEM — PT ARDATA MEDIA]', $recovery);
        $this->assertStringContainsString('Server VPS kembali normal', $recovery);
        $this->assertStringContainsString('Target: VPS-Client-Web-02', $recovery);
        $this->assertStringContainsString('07 Des 2026, 15:00 WIB', $recovery);
    }

    public function test_incident_message_appends_ai_summary_when_present(): void
    {
        $fonnte = new FonnteService;

        $log = new ErrorLog([
            'target_type' => 'website',
            'target_name' => 'ardatamedia.co.id',
            'category' => 'website_down',
            'http_code' => '502 Bad Gateway',
            'initial_url' => 'https://ardatamedia.co.id',
            'ai_summary' => "Penyebab Kemungkinan:\nBackend PHP-FPM berhenti.\n\nLangkah Perbaikan Cepat:\n1. Restart service PHP-FPM.",
            'occurred_at' => Carbon::parse('2026-12-07 14:25:00', 'Asia/Jakarta')->utc(),
            'last_occurred_at' => Carbon::parse('2026-12-07 14:25:00', 'Asia/Jakarta')->utc(),
        ]);

        $msg = $fonnte->buildIncidentMessage($log);
        $this->assertStringContainsString('Analisa AI:', $msg);
        $this->assertStringContainsString('Restart service PHP-FPM.', $msg);
    }
}
