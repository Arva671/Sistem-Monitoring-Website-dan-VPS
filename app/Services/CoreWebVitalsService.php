<?php

namespace App\Services;

use App\Models\SeoCwvCheck;
use App\Models\SeoProperty;
use Illuminate\Support\Facades\Http;
use Throwable;

class CoreWebVitalsService
{
    private const DEFAULT_ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    public function __construct(
        protected SeoAlertService $seoAlertService
    ) {}

    public function isApiKeyConfigured(): bool
    {
        return trim((string) config('services.pagespeed.key', '')) !== '';
    }

    /**
     * Check both mobile and desktop Core Web Vitals for an SEO property and persist results.
     *
     * @return array{mobile: SeoCwvCheck, desktop: SeoCwvCheck}
     */
    public function checkProperty(SeoProperty $property, ?string $targetUrl = null): array
    {
        $url = trim((string) ($targetUrl ?: $property->base_url));
        $mobile = $this->checkStrategy($property, 'mobile', $url);
        $desktop = $this->checkStrategy($property, 'desktop', $url);

        $property->update(['last_cwv_checked_at' => now()]);

        return [
            'mobile' => $mobile,
            'desktop' => $desktop,
        ];
    }

    /**
     * Fetch official Google PageSpeed Insights v5 metrics for one strategy (mobile | desktop)
     * and alert via Fonnte if overall status regresses from good -> poor.
     */
    public function checkStrategy(SeoProperty $property, string $strategy, ?string $targetUrl = null): SeoCwvCheck
    {
        $url = trim((string) ($targetUrl ?: $property->base_url));
        $previous = SeoCwvCheck::query()
            ->where('seo_property_id', $property->id)
            ->where('strategy', $strategy)
            ->latest('checked_at')
            ->first();

        $apiKey = trim((string) config('services.pagespeed.key', ''));
        $endpoint = (string) config('services.pagespeed.endpoint', self::DEFAULT_ENDPOINT);

        if ($apiKey === '') {
            return SeoCwvCheck::query()->create([
                'seo_property_id' => $property->id,
                'strategy' => $strategy,
                'target_url' => $url,
                'performance_score' => null,
                'data_source' => 'unconfigured',
                'overall_status' => 'unconfigured',
                'raw_metrics' => ['error' => 'PAGESPEED_API_KEY belum dikonfigurasi di file .env.'],
                'checked_at' => now(),
            ]);
        }

        try {
            $response = Http::timeout(45)
                ->connectTimeout(10)
                ->acceptJson()
                ->get($endpoint, [
                    'url' => $url,
                    'strategy' => $strategy,
                    'category' => 'performance',
                    'key' => $apiKey,
                ]);

            $payload = $response->json();
            if (! $response->successful() || ! is_array($payload)) {
                $errMsg = is_array($payload) && isset($payload['error']['message'])
                    ? (string) $payload['error']['message']
                    : 'PageSpeed Insights API mengembalikan HTTP '.$response->status();

                return SeoCwvCheck::query()->create([
                    'seo_property_id' => $property->id,
                    'strategy' => $strategy,
                    'target_url' => $url,
                    'performance_score' => null,
                    'data_source' => 'error',
                    'overall_status' => 'error',
                    'raw_metrics' => ['http_status' => $response->status(), 'error' => $errMsg],
                    'checked_at' => now(),
                ]);
            }

            $parsed = $this->parsePageSpeedPayload($payload);

            $check = SeoCwvCheck::query()->create([
                'seo_property_id' => $property->id,
                'strategy' => $strategy,
                'target_url' => $url,
                'performance_score' => $parsed['performance_score'],
                'lcp_ms' => $parsed['lcp_ms'],
                'inp_ms' => $parsed['inp_ms'],
                'cls_score' => $parsed['cls_score'],
                'fcp_ms' => $parsed['fcp_ms'],
                'ttfb_ms' => $parsed['ttfb_ms'],
                'data_source' => $parsed['data_source'],
                'overall_status' => $parsed['overall_status'],
                'raw_metrics' => [
                    'strategy' => $strategy,
                    'field_available' => $parsed['field_available'],
                    'crux_overall' => $parsed['crux_overall'],
                ],
                'checked_at' => now(),
            ]);

            $this->seoAlertService->notifyCwvRegression(
                $property,
                $check,
                $previous?->overall_status,
                $property->website
            );

            return $check;
        } catch (Throwable $e) {
            return SeoCwvCheck::query()->create([
                'seo_property_id' => $property->id,
                'strategy' => $strategy,
                'target_url' => $url,
                'performance_score' => null,
                'data_source' => 'error',
                'overall_status' => 'error',
                'raw_metrics' => ['error' => mb_substr($e->getMessage(), 0, 200)],
                'checked_at' => now(),
            ]);
        }
    }

    /**
     * Parse official PageSpeed Insights v5 JSON extracting CrUX Field Data and Lighthouse Lab metrics.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     performance_score: int|null,
     *     lcp_ms: float|null,
     *     inp_ms: float|null,
     *     cls_score: float|null,
     *     fcp_ms: float|null,
     *     ttfb_ms: float|null,
     *     data_source: string,
     *     field_available: bool,
     *     crux_overall: string|null,
     *     overall_status: string
     * }
     */
    public function parsePageSpeedPayload(array $payload): array
    {
        $perfScoreRaw = $payload['lighthouseResult']['categories']['performance']['score'] ?? null;
        $perfScore = is_numeric($perfScoreRaw) ? (int) round((float) $perfScoreRaw * 100) : null;

        $fieldMetrics = is_array($payload['loadingExperience']['metrics'] ?? null)
            ? $payload['loadingExperience']['metrics']
            : [];
        $audits = is_array($payload['lighthouseResult']['audits'] ?? null)
            ? $payload['lighthouseResult']['audits']
            : [];

        $fieldLcp = $this->extractFieldPercentile($fieldMetrics, 'LARGEST_CONTENTFUL_PAINT_MS');
        $fieldInp = $this->extractFieldPercentile($fieldMetrics, 'INTERACTION_TO_NEXT_PAINT');
        $fieldClsRaw = $this->extractFieldPercentile($fieldMetrics, 'CUMULATIVE_LAYOUT_SHIFT_SCORE');
        $fieldCls = $fieldClsRaw !== null ? round($fieldClsRaw / 100, 3) : null;
        $fieldFcp = $this->extractFieldPercentile($fieldMetrics, 'FIRST_CONTENTFUL_PAINT_MS');
        $fieldTtfb = $this->extractFieldPercentile($fieldMetrics, 'EXPERIMENTAL_TIME_TO_FIRST_BYTE');

        $labLcp = $this->extractLabNumeric($audits, 'largest-contentful-paint');
        $labInp = $this->extractLabNumeric($audits, 'interaction-to-next-paint')
            ?? $this->extractLabNumeric($audits, 'experimental-interaction-to-next-paint');
        $labCls = $this->extractLabNumeric($audits, 'cumulative-layout-shift');
        $labFcp = $this->extractLabNumeric($audits, 'first-contentful-paint');
        $labTtfb = $this->extractLabNumeric($audits, 'server-response-time');

        $lcpMs = $fieldLcp ?? $labLcp;
        $inpMs = $fieldInp ?? $labInp;
        $clsScore = $fieldCls ?? ($labCls !== null ? round($labCls, 3) : null);
        $fcpMs = $fieldFcp ?? $labFcp;
        $ttfbMs = $fieldTtfb ?? $labTtfb;

        $fieldAvailable = $fieldLcp !== null || $fieldInp !== null || $fieldCls !== null;
        $dataSource = $fieldAvailable ? 'field_and_lab' : 'lab_only';
        $cruxOverall = isset($payload['loadingExperience']['overall_category'])
            ? (string) $payload['loadingExperience']['overall_category']
            : null;

        $overallStatus = $this->classifyOverallCwvStatus($perfScore, $lcpMs, $inpMs, $clsScore);

        return [
            'performance_score' => $perfScore,
            'lcp_ms' => $lcpMs !== null ? round($lcpMs, 1) : null,
            'inp_ms' => $inpMs !== null ? round($inpMs, 1) : null,
            'cls_score' => $clsScore,
            'fcp_ms' => $fcpMs !== null ? round($fcpMs, 1) : null,
            'ttfb_ms' => $ttfbMs !== null ? round($ttfbMs, 1) : null,
            'data_source' => $dataSource,
            'field_available' => $fieldAvailable,
            'crux_overall' => $cruxOverall,
            'overall_status' => $overallStatus,
        ];
    }

    public function classifyOverallCwvStatus(
        ?int $performanceScore,
        ?float $lcpMs,
        ?float $inpMs,
        ?float $clsScore
    ): string {
        if ($performanceScore === null && $lcpMs === null && $inpMs === null && $clsScore === null) {
            return 'error';
        }

        if (
            ($lcpMs !== null && $lcpMs > 4000)
            || ($inpMs !== null && $inpMs > 500)
            || ($clsScore !== null && $clsScore > 0.25)
            || ($performanceScore !== null && $performanceScore < 50)
        ) {
            return 'poor';
        }

        if (
            ($lcpMs !== null && $lcpMs > 2500)
            || ($inpMs !== null && $inpMs > 200)
            || ($clsScore !== null && $clsScore > 0.1)
            || ($performanceScore !== null && $performanceScore < 90)
        ) {
            return 'needs_improvement';
        }

        return 'good';
    }

    /**
     * @param  array<string, mixed>  $fieldMetrics
     */
    protected function extractFieldPercentile(array $fieldMetrics, string $key): ?float
    {
        $val = $fieldMetrics[$key]['percentile'] ?? null;

        return is_numeric($val) ? (float) $val : null;
    }

    /**
     * @param  array<string, mixed>  $audits
     */
    protected function extractLabNumeric(array $audits, string $auditKey): ?float
    {
        $val = $audits[$auditKey]['numericValue'] ?? null;

        return is_numeric($val) ? (float) $val : null;
    }
}
