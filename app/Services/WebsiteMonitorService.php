<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\Website;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class WebsiteMonitorService
{
    public function __construct(
        protected FonnteService $fonnteService
    ) {}

    /**
     * Check all registered websites sequentially.
     */
    public function checkAll(): Collection
    {
        $websites = Website::query()->orderBy('id')->get();

        foreach ($websites as $website) {
            $this->checkWebsite($website);
        }

        return Website::query()->orderByDesc('created_at')->get();
    }

    /**
     * Run HTTP availability, anti-redirect domain verification, and optional
     * dummy-account login endpoint check on a single website target.
     */
    public function checkWebsite(Website $website): Website
    {
        $targetUrl = trim($website->url);
        $expectedHost = $this->normalizeHost($targetUrl);
        $currentUrl = $targetUrl;
        $maxSameHostHops = 4;
        $hop = 0;

        $startNs = hrtime(true);
        $httpStatus = null;
        $liveStatus = 'down';
        $redirectTargetUrl = null;
        $responseTimeMs = null;

        try {
            while ($hop <= $maxSameHostHops) {
                $response = Http::timeout(12)
                    ->connectTimeout(7)
                    ->withoutRedirecting()
                    ->withoutVerifying()
                    ->withHeaders([
                        'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media Monitoring)',
                        'Accept' => 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                    ])
                    ->get($currentUrl);

                $responseTimeMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
                $httpStatus = $response->status();

                if ($this->isRedirectStatus($httpStatus)) {
                    $locationHeader = trim((string) $response->header('Location', ''));
                    $resolvedLocation = $this->resolveRedirectUrl($currentUrl, $locationHeader);
                    $redirectHost = $this->normalizeHost($resolvedLocation);

                    if ($resolvedLocation === '' || ($redirectHost !== '' && $redirectHost !== $expectedHost)) {
                        $liveStatus = 'redirect';
                        $redirectTargetUrl = $resolvedLocation ?: ($locationHeader ?: 'URL tujuan tidak diketahui');

                        $this->recordIncident($website, [
                            'category' => 'redirect_detected',
                            'http_code' => $this->formatHttpCode($httpStatus),
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'redirect_url' => $redirectTargetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                                sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                                sprintf('Location: %s', $redirectTargetUrl),
                                sprintf('Validasi Konten: Gagal (Domain tujuan %s tidak cocok dengan %s)', $redirectHost ?: 'asing', $expectedHost),
                            ]),
                        ]);
                        break;
                    }

                    // Canonical redirect within the exact same domain (e.g. http -> https or non-www -> www)
                    $currentUrl = $resolvedLocation;
                    $hop++;

                    if ($hop > $maxSameHostHops) {
                        $liveStatus = 'down';
                        $this->recordIncident($website, [
                            'category' => 'website_down',
                            'http_code' => $this->formatHttpCode($httpStatus),
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($targetUrl)),
                                'Batas pengalihan internal terlampaui (> 4 redirect beruntun).',
                                'Validasi Ketersediaan: Gagal (Terdeteksi redirect loop)',
                            ]),
                        ]);
                        break;
                    }

                    continue;
                }

                if ($httpStatus >= 200 && $httpStatus < 400) {
                    $liveStatus = 'online';
                    $redirectTargetUrl = null;
                } else {
                    $liveStatus = 'down';
                    $redirectTargetUrl = null;

                    $this->recordIncident($website, [
                        'category' => 'website_down',
                        'http_code' => $this->formatHttpCode($httpStatus),
                        'response_time_ms' => $responseTimeMs,
                        'initial_url' => $targetUrl,
                        'technical_log' => implode("\n", [
                            sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                            sprintf('Host: %s', parse_url($currentUrl, PHP_URL_HOST) ?: $expectedHost),
                            sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                            sprintf('Validasi Ketersediaan: Gagal (Server mengembalikan status %d)', $httpStatus),
                        ]),
                    ]);
                }

                break;
            }
        } catch (Throwable $e) {
            $responseTimeMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $liveStatus = 'down';
            $httpStatus = null;
            $redirectTargetUrl = null;

            $this->recordIncident($website, [
                'category' => 'website_down',
                'http_code' => 'Connection Error',
                'response_time_ms' => $responseTimeMs,
                'initial_url' => $targetUrl,
                'technical_log' => implode("\n", [
                    sprintf('GET %s HTTP/1.1', $this->extractPath($targetUrl)),
                    sprintf('Host: %s', parse_url($targetUrl, PHP_URL_HOST) ?: $targetUrl),
                    'Koneksi jaringan / TLS / DNS gagal sebelum menerima respons HTTP.',
                    'Detail Error: '.$this->cleanExceptionMessage($e->getMessage()),
                ]),
            ]);
        }

        // Step 2: Check System Function / Automated Dummy Login if configured
        $loginStatus = 'na';
        if ($website->check_category === 'live_and_system') {
            if ($liveStatus !== 'online') {
                $loginStatus = 'failed';
            } else {
                $loginCheck = $this->performDummyLoginCheck($website);
                $loginStatus = $loginCheck['status'];
                if (isset($loginCheck['total_ms']) && $responseTimeMs !== null) {
                    $responseTimeMs = max($responseTimeMs, $loginCheck['total_ms']);
                }
            }
        }

        $website->update([
            'http_status' => $httpStatus,
            'live_status' => $liveStatus,
            'redirect_target_url' => $redirectTargetUrl,
            'login_status' => $loginStatus,
            'response_time_ms' => $responseTimeMs,
            'last_checked_at' => now(),
        ]);

        return $website->fresh();
    }

    /**
     * Execute automated POST request against the website's login endpoint using
     * the stored dummy monitoring credentials.
     *
     * @return array{status: string, total_ms?: int}
     */
    protected function performDummyLoginCheck(Website $website): array
    {
        $endpoint = trim((string) $website->login_endpoint_url);
        if ($endpoint === '') {
            $this->recordIncident($website, [
                'category' => 'login_failed',
                'http_code' => 'Endpoint Kosong',
                'response_time_ms' => 0,
                'initial_url' => $website->url,
                'technical_log' => implode("\n", [
                    'Konfigurasi endpoint login tidak ditemukan.',
                    'Validasi Login: Gagal (URL Endpoint Login / Register belum diisi)',
                ]),
            ]);

            return ['status' => 'failed', 'total_ms' => 0];
        }

        $loginStartNs = hrtime(true);

        try {
            $payload = [
                'email' => (string) $website->dummy_email,
                'username' => (string) $website->dummy_email,
                'password' => (string) $website->dummy_password,
            ];

            $response = Http::timeout(12)
                ->connectTimeout(7)
                ->withoutRedirecting()
                ->withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media System Auth Probe)',
                    'Accept' => 'application/json, text/html;q=0.8',
                ])
                ->post($endpoint, $payload);

            $elapsedMs = (int) round((hrtime(true) - $loginStartNs) / 1_000_000);
            $status = $response->status();
            $json = $response->json();

            $explicitJsonFailure = is_array($json) && (
                (array_key_exists('success', $json) && $json['success'] === false)
                || (isset($json['status']) && in_array(strtolower((string) $json['status']), ['error', 'fail', 'failed'], true))
            );

            $sameDomainRedirectSuccess = in_array($status, [302, 303], true)
                && $this->isValidPostLoginRedirect($endpoint, (string) $response->header('Location', ''));

            if ((($status >= 200 && $status < 300) || $sameDomainRedirectSuccess) && ! $explicitJsonFailure) {
                return ['status' => 'success', 'total_ms' => $elapsedMs];
            }

            $codeLabel = $this->formatHttpCode($status);
            $reason = $explicitJsonFailure
                ? 'Respons JSON menolak autentikasi akun simulasi'
                : 'Endpoint autentikasi mengembalikan status '.$codeLabel;

            $this->recordIncident($website, [
                'category' => 'login_failed',
                'http_code' => $codeLabel,
                'response_time_ms' => $elapsedMs,
                'initial_url' => $endpoint,
                'technical_log' => implode("\n", [
                    sprintf('POST %s HTTP/1.1', $this->extractPath($endpoint)),
                    sprintf('Akun Uji: %s', $website->dummy_email ?: '-'),
                    sprintf('HTTP/1.1 %s (%d ms)', $codeLabel, $elapsedMs),
                    sprintf('Validasi Login: Gagal (%s)', $reason),
                ]),
            ]);

            return ['status' => 'failed', 'total_ms' => $elapsedMs];
        } catch (Throwable $e) {
            $elapsedMs = (int) round((hrtime(true) - $loginStartNs) / 1_000_000);

            $this->recordIncident($website, [
                'category' => 'login_failed',
                'http_code' => 'Timeout / Error',
                'response_time_ms' => $elapsedMs,
                'initial_url' => $endpoint,
                'technical_log' => implode("\n", [
                    sprintf('POST %s HTTP/1.1', $this->extractPath($endpoint)),
                    sprintf('Akun Uji: %s', $website->dummy_email ?: '-'),
                    'Validasi Login: Gagal ('.$this->cleanExceptionMessage($e->getMessage()).')',
                ]),
            ]);

            return ['status' => 'failed', 'total_ms' => $elapsedMs];
        }
    }

    /**
     * Persist an ErrorLog record and dispatch Fonnte WhatsApp notification.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function recordIncident(Website $website, array $attributes): ErrorLog
    {
        $targetDisplay = parse_url($website->url, PHP_URL_HOST) ?: $website->name;

        $log = ErrorLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => $targetDisplay,
            'category' => $attributes['category'],
            'http_code' => $attributes['http_code'] ?? null,
            'response_time_ms' => $attributes['response_time_ms'] ?? null,
            'initial_url' => $attributes['initial_url'] ?? $website->url,
            'redirect_url' => $attributes['redirect_url'] ?? null,
            'technical_log' => $attributes['technical_log'] ?? null,
            'wa_sent' => false,
            'status' => 'unresolved',
            'occurred_at' => now(),
        ]);

        $this->fonnteService->sendIncidentAlert($log);

        return $log;
    }

    protected function isRedirectStatus(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    protected function normalizeHost(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    protected function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if ($location === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $scheme = parse_url($baseUrl, PHP_URL_SCHEME) ?: 'https';
        $host = parse_url($baseUrl, PHP_URL_HOST) ?: '';
        $port = parse_url($baseUrl, PHP_URL_PORT);
        $origin = $scheme.'://'.$host.($port ? ':'.$port : '');

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.'/'.ltrim($location, '/');
    }

    protected function isValidPostLoginRedirect(string $endpoint, string $location): bool
    {
        if ($location === '') {
            return false;
        }

        $resolved = $this->resolveRedirectUrl($endpoint, $location);
        if ($this->normalizeHost($resolved) !== $this->normalizeHost($endpoint)) {
            return false;
        }

        $path = strtolower((string) parse_url($resolved, PHP_URL_PATH));

        return ! str_contains($path, 'login') && ! str_contains($path, 'error');
    }

    protected function extractPath(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $base = $path !== '' ? $path : '/';

        return $query !== '' ? $base.'?'.$query : $base;
    }

    protected function formatHttpCode(int $status): string
    {
        $text = SymfonyResponse::$statusTexts[$status] ?? 'HTTP Response';

        return sprintf('%d %s', $status, $text);
    }

    protected function cleanExceptionMessage(string $message): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $message) ?? $message);

        return mb_strlen($clean) > 220 ? mb_substr($clean, 0, 217).'...' : $clean;
    }
}
