<?php

namespace App\Services;

use App\Models\SeoCwvCheck;
use App\Models\SeoIndexCheck;
use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use Illuminate\Support\Facades\Log;
use Throwable;

class SeoAlertService
{
    public function __construct(
        protected FonnteService $fonnteService
    ) {}

    /**
     * Send WhatsApp alert strictly on real indexing, noindex, HTTP error, or canonical mismatch regressions.
     *
     * @param  array<string, mixed>  $audit
     * @return array{sent: bool, reason: string}
     */
    public function notifyIndexOrTechnicalRegression(
        SeoUrl $seoUrl,
        SeoIndexCheck $check,
        string $previousStatus,
        ?string $previousCanonicalStatus,
        array $audit,
        ?Website $website = null
    ): array {
        if ($website?->is_maintenance) {
            return ['sent' => false, 'reason' => 'Website dalam mode maintenance.'];
        }

        $isCriticalDeindex = $check->index_status === 'deindexed' && $previousStatus !== 'deindexed';
        $isCanonicalRegression = ($previousCanonicalStatus === 'valid')
            && (($check->canonical_status ?? $audit['canonical_status'] ?? null) === 'mismatch');
        $isCriticalTechnicalBlock = $check->index_status === 'blocked_technical'
            && $previousStatus !== 'blocked_technical'
            && (
                (bool) ($audit['has_noindex'] ?? false)
                || (($audit['http_status'] ?? null) !== null && (int) $audit['http_status'] >= 400)
                || ! ((bool) ($audit['robots_allowed'] ?? true))
                || $isCanonicalRegression
            );

        if (! $isCriticalDeindex && ! $isCanonicalRegression && ! $isCriticalTechnicalBlock) {
            return ['sent' => false, 'reason' => 'Tidak ada transisi regresi SEO yang memerlukan alert.'];
        }

        $heading = match (true) {
            $isCriticalDeindex => 'URL Terdeteksi DE-INDEX dari Google Search',
            $isCanonicalRegression => 'Regresi Canonical Tag (Valid -> Mismatch)',
            default => 'Halaman Terblokir Teknis (noindex / Error HTTP / robots.txt)',
        };

        $detailLines = [
            'URL: '.$seoUrl->url,
            'Metode: '.match ($check->method_used) {
                'gsc_api' => 'GSC URL Inspection API (Resmi)',
                'serper' => 'SERP API Indikatif (site:)',
                default => 'Pra-Audit Teknis HTTP/HTML',
            },
            'HTTP Status: '.($check->http_status ?? 'Timeout / Error'),
            'Diagnosa: '.$check->diagnosis_summary,
            'Saran: '.$check->recommended_action,
        ];

        return $this->dispatchAlert($seoUrl->url, (int) $seoUrl->id, $heading, $detailLines);
    }

    /**
     * Send WhatsApp alert when robots.txt newly blocks Googlebot or tracked AI crawlers.
     *
     * @param  array<int, string>  $newlyBlockedBots
     * @return array{sent: bool, reason: string}
     */
    public function notifyRobotsAndAiCrawlerRegression(
        SeoProperty $property,
        array $newlyBlockedBots,
        ?Website $website = null
    ): array {
        if ($newlyBlockedBots === []) {
            return ['sent' => false, 'reason' => 'Tidak ada bot baru yang diblokir di robots.txt.'];
        }

        if ($website?->is_maintenance) {
            return ['sent' => false, 'reason' => 'Website dalam mode maintenance.'];
        }

        $targetId = 100000 + (int) $property->id;
        $detailLines = [
            'Domain: '.$property->base_url,
            'Bot yang baru diblokir: '.implode(', ', $newlyBlockedBots),
            'Periksa file /robots.txt agar Googlebot & AI crawler yang diinginkan tidak terblokir secara tidak sengaja.',
        ];

        return $this->dispatchAlert(
            $property->name,
            $targetId,
            'Perubahan robots.txt Memblokir Crawler',
            $detailLines
        );
    }

    /**
     * Send WhatsApp alert when Core Web Vitals drops cleanly from good -> poor.
     *
     * @return array{sent: bool, reason: string}
     */
    public function notifyCwvRegression(
        SeoProperty $property,
        SeoCwvCheck $currentCheck,
        ?string $previousOverallStatus,
        ?Website $website = null
    ): array {
        if ($previousOverallStatus !== 'good' || $currentCheck->overall_status !== 'poor') {
            return ['sent' => false, 'reason' => 'Tidak ada penurunan drastis CWV (Good -> Poor).'];
        }

        if ($website?->is_maintenance) {
            return ['sent' => false, 'reason' => 'Website dalam mode maintenance.'];
        }

        $targetId = 200000 + (int) $property->id;
        $detailLines = [
            'URL: '.$currentCheck->target_url,
            'Strategi: '.strtoupper($currentCheck->strategy),
            sprintf(
                'Skor Performance: %s/100 | LCP: %sms | INP: %sms | CLS: %s',
                $currentCheck->performance_score ?? '-',
                $currentCheck->lcp_ms ?? '-',
                $currentCheck->inp_ms ?? '-',
                $currentCheck->cls_score ?? '-'
            ),
            'Performa Core Web Vitals turun drastis dari Good menjadi Poor. Periksa ukuran aset/JS & TTFB server.',
        ];

        return $this->dispatchAlert(
            $property->name.' (CWV '.ucfirst($currentCheck->strategy).')',
            $targetId,
            'Penurunan Drastis Core Web Vitals (Good -> Poor)',
            $detailLines
        );
    }

    /**
     * @param  array<int, string>  $detailLines
     * @return array{sent: bool, reason: string}
     */
    protected function dispatchAlert(string $targetName, int $targetId, string $heading, array $detailLines): array
    {
        try {
            return $this->fonnteService->sendSeoAlert($targetName, $targetId, $heading, $detailLines);
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim alert SEO ke Fonnte.', ['error' => $e->getMessage()]);

            return ['sent' => false, 'reason' => $e->getMessage()];
        }
    }
}
