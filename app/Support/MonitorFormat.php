<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

class MonitorFormat
{
    private const SHORT_MONTHS = [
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

    private const FULL_MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public static function toWib(mixed $dateInput = null): ?Carbon
    {
        if ($dateInput === null || $dateInput === '') {
            return null;
        }

        if ($dateInput instanceof CarbonInterface) {
            return Carbon::instance($dateInput)->timezone('Asia/Jakarta');
        }

        try {
            return Carbon::parse((string) $dateInput)->timezone('Asia/Jakarta');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function dateChip(mixed $dateInput = null): string
    {
        $dt = self::toWib($dateInput ?? now());
        if (! $dt) {
            return '-';
        }

        $month = self::SHORT_MONTHS[(int) $dt->format('n')] ?? $dt->format('M');

        return sprintf('%s %s %s', $dt->format('d'), $month, $dt->format('Y'));
    }

    public static function fullDateId(mixed $dateInput = null): string
    {
        $dt = self::toWib($dateInput ?? now());
        if (! $dt) {
            return '-';
        }

        $month = self::FULL_MONTHS[(int) $dt->format('n')] ?? $dt->format('F');

        return sprintf('%d %s %s', (int) $dt->format('j'), $month, $dt->format('Y'));
    }

    public static function timeWib(mixed $dateInput, bool $includeSeconds = false): string
    {
        $dt = self::toWib($dateInput);
        if (! $dt) {
            return 'Belum dicek';
        }

        return $includeSeconds
            ? $dt->format('H:i:s').' WIB'
            : $dt->format('H:i').' WIB';
    }

    public static function logTimestamp(mixed $dateInput): string
    {
        $dt = self::toWib($dateInput);
        if (! $dt) {
            return '-';
        }

        $month = self::SHORT_MONTHS[(int) $dt->format('n')] ?? $dt->format('M');

        return sprintf('%s %s %s, %s', $dt->format('d'), $month, $dt->format('Y'), $dt->format('H:i'));
    }

    public static function drawerTimestamp(mixed $dateInput): string
    {
        $dt = self::toWib($dateInput);
        if (! $dt) {
            return 'Belum pernah dicek';
        }

        $month = self::SHORT_MONTHS[(int) $dt->format('n')] ?? $dt->format('M');

        return sprintf('%s %s %s • %s WIB', $dt->format('d'), $month, $dt->format('Y'), $dt->format('H:i:s'));
    }

    public static function responseTime(?int $ms): string
    {
        if ($ms === null) {
            return '—';
        }

        return number_format($ms, 0, ',', '.').' ms';
    }

    public static function percentageId(float|int|null $value): string
    {
        $num = round((float) ($value ?? 0), 1);
        if (floor($num) == $num) {
            return number_format($num, 0, ',', '.');
        }

        return number_format($num, 1, ',', '.');
    }

    /**
     * @return array{label: string, tone: string, isWarn: bool}
     */
    public static function categoryMeta(string $category, string $context = 'log'): array
    {
        return match ($category) {
            'redirect_detected' => [
                'label' => $context === 'dashboard' ? 'Terdeteksi Redirect' : 'Redirect ke URL Asing',
                'tone' => 'tone-danger',
                'isWarn' => false,
            ],
            'login_failed' => [
                'label' => 'Login/Backend Gagal',
                'tone' => 'tone-danger',
                'isWarn' => false,
            ],
            'vps_resource_full' => [
                'label' => $context === 'dashboard' ? 'VPS Resource Penuh' : 'Resource VPS Penuh',
                'tone' => 'tone-warn',
                'isWarn' => true,
            ],
            default => [
                'label' => 'Website Down',
                'tone' => 'tone-danger',
                'isWarn' => false,
            ],
        };
    }

    /**
     * @return array{label: string, tone: string, cardClass: string}
     */
    public static function vpsStatusMeta(string $status): array
    {
        return match ($status) {
            'aman' => ['label' => 'Aman', 'tone' => 'tone-ok', 'cardClass' => ''],
            'warning' => ['label' => 'Warning', 'tone' => 'tone-warn', 'cardClass' => 'server-warning'],
            'penuh' => ['label' => 'Penuh', 'tone' => 'tone-danger', 'cardClass' => 'server-critical'],
            default => ['label' => 'Menunggu Cek', 'tone' => 'tone-neutral', 'cardClass' => ''],
        };
    }

    public static function metricTone(float|int $value, int $threshold = 85): string
    {
        $val = (float) $value;
        $critical = max(90, $threshold);
        if ($val >= $critical) {
            return 'tone-danger';
        }
        if ($val >= $threshold) {
            return 'tone-warn';
        }

        return 'tone-accent';
    }

    /**
     * @param  array<string, mixed>  $kpis
     */
    public static function problemBreakdown(array $kpis): string
    {
        if ((int) ($kpis['problem_websites'] ?? 0) === 0) {
            return 'Tidak ada gangguan aktif';
        }

        $parts = [];
        if (($kpis['down_websites'] ?? 0) > 0) {
            $parts[] = $kpis['down_websites'].' Down';
        }
        if (($kpis['redirect_websites'] ?? 0) > 0) {
            $parts[] = $kpis['redirect_websites'].' Redirect';
        }
        if (($kpis['login_failed_websites'] ?? 0) > 0) {
            $parts[] = $kpis['login_failed_websites'].' Login Gagal';
        }

        return count($parts) > 0
            ? implode(', ', $parts)
            : $kpis['problem_websites'].' Target Bermasalah';
    }
}
