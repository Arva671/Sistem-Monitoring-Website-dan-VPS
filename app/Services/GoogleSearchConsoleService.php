<?php

namespace App\Services;

use App\Models\SeoGscDailyMetric;
use App\Models\SeoProperty;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GoogleSearchConsoleService
{
    private const SCOPE_READONLY = 'https://www.googleapis.com/auth/webmasters.readonly';

    private const INSPECT_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /**
     * Validate and decode a Google Service Account JSON credential string.
     *
     * @return array{client_email: string, private_key: string, token_uri: string}
     */
    public function parseServiceAccountJson(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Format Service Account JSON tidak valid.');
        }

        $clientEmail = trim((string) ($decoded['client_email'] ?? ''));
        $privateKey = (string) ($decoded['private_key'] ?? '');
        $tokenUri = trim((string) ($decoded['token_uri'] ?? 'https://oauth2.googleapis.com/token'));

        if ($clientEmail === '' || $privateKey === '') {
            throw new RuntimeException('Service Account JSON wajib memiliki client_email dan private_key.');
        }

        return [
            'client_email' => $clientEmail,
            'private_key' => $privateKey,
            'token_uri' => $tokenUri,
        ];
    }

    /**
     * Inspect a single URL via the official Google Search Console URL Inspection API.
     *
     * @return array{
     *     ok: bool,
     *     http_status: int|null,
     *     verdict: string|null,
     *     coverage_state: string|null,
     *     robots_txt_state: string|null,
     *     indexing_state: string|null,
     *     page_fetch_state: string|null,
     *     google_canonical: string|null,
     *     user_canonical: string|null,
     *     last_crawl_time: Carbon|null,
     *     error: string|null,
     *     raw: array<string, mixed>|null
     * }
     */
    public function inspectUrl(SeoProperty $property, string $inspectionUrl): array
    {
        if (! $property->hasGscCredentials()) {
            return $this->failureResult(null, 'Kredensial Service Account JSON atau Site URL GSC belum dikonfigurasi.');
        }

        if ($property->remainingDailyGscQuota() <= 0) {
            return $this->failureResult(429, 'Kuota harian GSC URL Inspection API (2.000/hari) pada properti ini telah habis.');
        }

        try {
            $credentials = $this->parseServiceAccountJson((string) $property->resolvedGscServiceAccountJson());
            $accessToken = $this->getAccessToken($credentials);
            $wasAutoDerived = trim((string) $property->gsc_site_url) === '';
            $primarySiteUrl = (string) $property->resolvedGscSiteUrl();

            $response = Http::timeout(15)
                ->connectTimeout(8)
                ->withToken($accessToken)
                ->acceptJson()
                ->post(self::INSPECT_ENDPOINT, [
                    'inspectionUrl' => $inspectionUrl,
                    'siteUrl' => $primarySiteUrl,
                ]);

            $this->incrementQuotaCounter($property);

            $status = $response->status();
            $payload = $response->json();

            if ($status === 403 && $wasAutoDerived && str_starts_with($primarySiteUrl, 'sc-domain:')) {
                $fallbackCandidates = $this->buildUrlPrefixFallbacks($inspectionUrl, (string) $property->base_url);
                foreach ($fallbackCandidates as $fallbackSiteUrl) {
                    $retryRes = Http::timeout(15)
                        ->connectTimeout(8)
                        ->withToken($accessToken)
                        ->acceptJson()
                        ->post(self::INSPECT_ENDPOINT, [
                            'inspectionUrl' => $inspectionUrl,
                            'siteUrl' => $fallbackSiteUrl,
                        ]);

                    if ($retryRes->successful()) {
                        $response = $retryRes;
                        $status = $retryRes->status();
                        $payload = $retryRes->json();
                        $property->update(['gsc_site_url' => $fallbackSiteUrl]);
                        break;
                    }
                }
            }

            if ($status === 403) {
                return $this->failureResult(
                    403,
                    sprintf(
                        'Akses GSC ditolak (403 Forbidden). Pastikan email %s sudah ditambahkan sebagai Owner pada properti "%s".',
                        $credentials['client_email'],
                        $property->resolvedGscSiteUrl()
                    ),
                    is_array($payload) ? $payload : null
                );
            }

            if ($status === 429) {
                return $this->failureResult(
                    429,
                    'Rate limit GSC URL Inspection API tercapai (429 Too Many Requests). Coba lagi beberapa saat.',
                    is_array($payload) ? $payload : null
                );
            }

            if (! $response->successful() || ! is_array($payload)) {
                $apiMsg = is_array($payload) && isset($payload['error']['message'])
                    ? (string) $payload['error']['message']
                    : 'GSC API mengembalikan status HTTP '.$status;

                return $this->failureResult($status, $apiMsg, is_array($payload) ? $payload : null);
            }

            $indexResult = $payload['inspectionResult']['indexStatusResult'] ?? [];
            if (! is_array($indexResult)) {
                $indexResult = [];
            }

            $lastCrawlRaw = $indexResult['lastCrawlTime'] ?? null;
            $lastCrawlTime = null;
            if (is_string($lastCrawlRaw) && $lastCrawlRaw !== '') {
                try {
                    $lastCrawlTime = Carbon::parse($lastCrawlRaw);
                } catch (Throwable) {
                    $lastCrawlTime = null;
                }
            }

            return [
                'ok' => true,
                'http_status' => $status,
                'verdict' => isset($indexResult['verdict']) ? (string) $indexResult['verdict'] : null,
                'coverage_state' => isset($indexResult['coverageState']) ? (string) $indexResult['coverageState'] : null,
                'robots_txt_state' => isset($indexResult['robotsTxtState']) ? (string) $indexResult['robotsTxtState'] : null,
                'indexing_state' => isset($indexResult['indexingState']) ? (string) $indexResult['indexingState'] : null,
                'page_fetch_state' => isset($indexResult['pageFetchState']) ? (string) $indexResult['pageFetchState'] : null,
                'google_canonical' => isset($indexResult['googleCanonical']) ? (string) $indexResult['googleCanonical'] : null,
                'user_canonical' => isset($indexResult['userCanonical']) ? (string) $indexResult['userCanonical'] : null,
                'last_crawl_time' => $lastCrawlTime,
                'error' => null,
                'raw' => $indexResult,
            ];
        } catch (Throwable $e) {
            return $this->failureResult(null, 'Gagal menghubungi Google Search Console API: '.$e->getMessage());
        }
    }

    /**
     * Test Service Account OAuth 2.0 authentication and property access against GSC.
     *
     * @return array{success: bool, message: string}
     */
    public function verifyConnection(SeoProperty $property): array
    {
        $result = $this->inspectUrl($property, $property->base_url);

        if ($result['ok']) {
            return [
                'success' => true,
                'message' => sprintf(
                    'Koneksi GSC berhasil! Verdict beranda: %s (%s).',
                    $result['verdict'] ?: 'N/A',
                    $result['coverage_state'] ?: 'Terhubung'
                ),
            ];
        }

        return [
            'success' => false,
            'message' => $result['error'] ?: 'Gagal memverifikasi akses properti GSC.',
        ];
    }

    /**
     * Pull 28-day daily Search Analytics performance metrics (clicks, impressions, CTR, position)
     * from the official Google Search Console API and persist to seo_gsc_daily_metrics.
     *
     * @return array{
     *     ok: bool,
     *     http_status: int|null,
     *     synced_days: int,
     *     total_clicks: int,
     *     total_impressions: int,
     *     avg_ctr: float,
     *     avg_position: float,
     *     error: string|null
     * }
     */
    public function syncSearchAnalyticsTrends(SeoProperty $property, int $days = 28): array
    {
        if (! $property->hasGscCredentials()) {
            return [
                'ok' => false,
                'http_status' => null,
                'synced_days' => 0,
                'total_clicks' => 0,
                'total_impressions' => 0,
                'avg_ctr' => 0.0,
                'avg_position' => 0.0,
                'error' => 'Kredensial Service Account JSON atau Site URL GSC belum dikonfigurasi.',
            ];
        }

        $days = max(1, min(90, $days));
        $endDate = now()->timezone('UTC')->subDay()->toDateString();
        $startDate = now()->timezone('UTC')->subDays($days)->toDateString();

        try {
            $credentials = $this->parseServiceAccountJson((string) $property->resolvedGscServiceAccountJson());
            $accessToken = $this->getAccessToken($credentials);
            $encodedSiteUrl = rawurlencode((string) $property->resolvedGscSiteUrl());
            $endpoint = sprintf('https://www.googleapis.com/webmasters/v3/sites/%s/searchAnalytics/query', $encodedSiteUrl);

            $response = Http::timeout(15)
                ->connectTimeout(8)
                ->withToken($accessToken)
                ->acceptJson()
                ->post($endpoint, [
                    'startDate' => $startDate,
                    'endDate' => $endDate,
                    'dimensions' => ['date'],
                    'rowLimit' => $days,
                ]);

            $status = $response->status();
            $payload = $response->json();

            if ($status === 403) {
                return [
                    'ok' => false,
                    'http_status' => 403,
                    'synced_days' => 0,
                    'total_clicks' => 0,
                    'total_impressions' => 0,
                    'avg_ctr' => 0.0,
                    'avg_position' => 0.0,
                    'error' => sprintf(
                        'Akses GSC Search Analytics ditolak (403). Pastikan email %s memiliki akses di properti "%s".',
                        $credentials['client_email'],
                        $property->gsc_site_url
                    ),
                ];
            }

            if ($status === 429) {
                return [
                    'ok' => false,
                    'http_status' => 429,
                    'synced_days' => 0,
                    'total_clicks' => 0,
                    'total_impressions' => 0,
                    'avg_ctr' => 0.0,
                    'avg_position' => 0.0,
                    'error' => 'Rate limit GSC Search Analytics tercapai (429 Too Many Requests).',
                ];
            }

            if (! $response->successful() || ! is_array($payload)) {
                $msg = is_array($payload) && isset($payload['error']['message'])
                    ? (string) $payload['error']['message']
                    : 'GSC Search Analytics API mengembalikan HTTP '.$status;

                return [
                    'ok' => false,
                    'http_status' => $status,
                    'synced_days' => 0,
                    'total_clicks' => 0,
                    'total_impressions' => 0,
                    'avg_ctr' => 0.0,
                    'avg_position' => 0.0,
                    'error' => $msg,
                ];
            }

            $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
            $synced = 0;
            $totalClicks = 0;
            $totalImpressions = 0;
            $positionSum = 0.0;

            foreach ($rows as $row) {
                $date = isset($row['keys'][0]) ? trim((string) $row['keys'][0]) : '';
                if ($date === '') {
                    continue;
                }

                $clicks = (int) ($row['clicks'] ?? 0);
                $impressions = (int) ($row['impressions'] ?? 0);
                $ctr = round((float) ($row['ctr'] ?? 0), 6);
                $position = round((float) ($row['position'] ?? 0), 2);

                SeoGscDailyMetric::query()->updateOrCreate(
                    [
                        'seo_property_id' => $property->id,
                        'metric_date' => $date,
                    ],
                    [
                        'clicks' => $clicks,
                        'impressions' => $impressions,
                        'ctr' => $ctr,
                        'position' => $position,
                    ]
                );

                $synced++;
                $totalClicks += $clicks;
                $totalImpressions += $impressions;
                $positionSum += $position;
            }

            $property->update(['last_gsc_synced_at' => now()]);

            return [
                'ok' => true,
                'http_status' => $status,
                'synced_days' => $synced,
                'total_clicks' => $totalClicks,
                'total_impressions' => $totalImpressions,
                'avg_ctr' => $totalImpressions > 0 ? round($totalClicks / $totalImpressions, 4) : 0.0,
                'avg_position' => $synced > 0 ? round($positionSum / $synced, 2) : 0.0,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'http_status' => null,
                'synced_days' => 0,
                'total_clicks' => 0,
                'total_impressions' => 0,
                'avg_ctr' => 0.0,
                'avg_position' => 0.0,
                'error' => 'Gagal menghubungi GSC Search Analytics API: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Obtain and cache an OAuth 2.0 access token via RS256 Service Account JWT assertion.
     *
     * @param  array{client_email: string, private_key: string, token_uri: string}  $credentials
     */
    protected function getAccessToken(array $credentials): string
    {
        $cacheKey = 'seo:gsc_token:'.hash('sha256', $credentials['client_email'].'|'.$credentials['token_uri']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials): string {
            $assertion = $this->buildSignedJwtAssertion($credentials);

            $response = Http::timeout(12)
                ->asForm()
                ->post($credentials['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ]);

            $payload = $response->json();
            if (! $response->successful() || ! is_array($payload) || empty($payload['access_token'])) {
                $msg = is_array($payload) && isset($payload['error_description'])
                    ? (string) $payload['error_description']
                    : 'HTTP '.$response->status();
                throw new RuntimeException('Gagal mendapatkan OAuth 2.0 access token Google: '.$msg);
            }

            return (string) $payload['access_token'];
        });
    }

    /**
     * Create a signed RS256 JWT assertion using OpenSSL without external SDK bloat.
     *
     * @param  array{client_email: string, private_key: string, token_uri: string}  $credentials
     */
    public function buildSignedJwtAssertion(array $credentials, ?int $issuedAt = null): string
    {
        $now = $issuedAt ?? time();
        $header = $this->base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ], JSON_THROW_ON_ERROR));

        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::SCOPE_READONLY,
            'aud' => $credentials['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header.'.'.$claims;
        $signature = '';
        $signed = openssl_sign($signingInput, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);

        if (! $signed) {
            throw new RuntimeException('Gagal menandatangani JWT Service Account (pastikan private_key RSA valid).');
        }

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    protected function incrementQuotaCounter(SeoProperty $property): void
    {
        $today = now()->timezone('UTC')->toDateString();
        $resetDate = $property->quota_reset_date?->toDateString();

        $nextCount = $resetDate === $today
            ? ((int) $property->daily_gsc_quota_used + 1)
            : 1;

        $property->update([
            'daily_gsc_quota_used' => $nextCount,
            'quota_reset_date' => $today,
        ]);
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Build URL-prefix fallback candidates (e.g. https://domain.com/ and https://www.domain.com/)
     * when a GSC property was verified as a URL-prefix property instead of sc-domain:.
     *
     * @return array<int, string>
     */
    protected function buildUrlPrefixFallbacks(string $inspectionUrl, string $baseUrl): array
    {
        $source = trim($baseUrl) !== '' ? trim($baseUrl) : trim($inspectionUrl);
        $parts = parse_url($source);
        if (! is_array($parts) || empty($parts['host'])) {
            return [];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $apexHost = preg_replace('/^www\./', '', $host) ?? $host;

        $candidates = [
            $scheme.'://'.$host.'/',
            $scheme.'://'.$apexHost.'/',
            $scheme.'://www.'.$apexHost.'/',
        ];

        return array_values(array_unique($candidates));
    }

    /**
     * @param  array<string, mixed>|null  $raw
     * @return array{
     *     ok: bool,
     *     http_status: int|null,
     *     verdict: null,
     *     coverage_state: null,
     *     robots_txt_state: null,
     *     indexing_state: null,
     *     page_fetch_state: null,
     *     google_canonical: null,
     *     user_canonical: null,
     *     last_crawl_time: null,
     *     error: string,
     *     raw: array<string, mixed>|null
     * }
     */
    protected function failureResult(?int $httpStatus, string $error, ?array $raw = null): array
    {
        return [
            'ok' => false,
            'http_status' => $httpStatus,
            'verdict' => null,
            'coverage_state' => null,
            'robots_txt_state' => null,
            'indexing_state' => null,
            'page_fetch_state' => null,
            'google_canonical' => null,
            'user_canonical' => null,
            'last_crawl_time' => null,
            'error' => $error,
            'raw' => $raw,
        ];
    }
}
