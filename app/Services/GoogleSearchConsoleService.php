<?php

namespace App\Services;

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
            $credentials = $this->parseServiceAccountJson((string) $property->gsc_service_account_json);
            $accessToken = $this->getAccessToken($credentials);

            $response = Http::timeout(15)
                ->connectTimeout(8)
                ->withToken($accessToken)
                ->acceptJson()
                ->post(self::INSPECT_ENDPOINT, [
                    'inspectionUrl' => $inspectionUrl,
                    'siteUrl' => trim((string) $property->gsc_site_url),
                ]);

            $this->incrementQuotaCounter($property);

            $status = $response->status();
            $payload = $response->json();

            if ($status === 403) {
                return $this->failureResult(
                    403,
                    sprintf(
                        'Akses GSC ditolak (403 Forbidden). Pastikan email %s sudah ditambahkan sebagai Owner pada properti "%s".',
                        $credentials['client_email'],
                        $property->gsc_site_url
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
