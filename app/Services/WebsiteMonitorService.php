<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\Website;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class WebsiteMonitorService
{
    /**
     * Signatures indicating a suspended, parked, or broken page despite HTTP 200 OK.
     *
     * @var array<int, string>
     */
    private const INVALID_CONTENT_SIGNATURES = [
        'account suspended',
        'this account has been suspended',
        'this domain has expired',
        'domain is parked',
        'buy this domain',
        'parked free, courtesy of',
        'fatal error:',
        'parse error:',
        '502 bad gateway',
        '503 service unavailable',
    ];

    public function __construct(
        protected IncidentService $incidentService
    ) {}

    /**
     * Check all active registered websites sequentially.
     */
    public function checkAll(): Collection
    {
        $websites = Website::query()->active()->orderBy('id')->get();

        foreach ($websites as $website) {
            $this->checkWebsite($website);
        }

        return Website::query()->orderByDesc('created_at')->get();
    }

    /**
     * Run scheduled checks only on active websites whose check interval is due.
     *
     * @return array{checked: int, skipped: int, healthy: int, incidents: int, resolved: int}
     */
    public function checkDue(bool $force = false): array
    {
        $websites = Website::query()->active()->orderBy('id')->get();
        $summary = [
            'checked' => 0,
            'skipped' => 0,
            'healthy' => 0,
            'incidents' => 0,
            'resolved' => 0,
        ];

        $now = now();

        foreach ($websites as $website) {
            if (! $force && ! $website->isDueForCheck($now)) {
                $summary['skipped']++;

                continue;
            }

            $wasProblematic = $website->isProblematic();
            $checked = $this->checkWebsite($website);
            $summary['checked']++;

            if ($checked->isHealthy()) {
                $summary['healthy']++;
                if ($wasProblematic) {
                    $summary['resolved']++;
                }
            } else {
                $summary['incidents']++;
            }
        }

        return $summary;
    }

    /**
     * Run HTTP availability, anti-redirect verification, HTML content integrity validation,
     * and optional dummy-account login endpoint check on a single website target.
     */
    public function checkWebsite(Website $website): Website
    {
        $targetDisplay = parse_url($website->url, PHP_URL_HOST) ?: $website->name;
        $liveProbe = $this->inspectLiveEndpoint($website, $targetDisplay);

        $httpStatus = $liveProbe['http_status'];
        $liveStatus = $liveProbe['live_status'];
        $contentStatus = $liveProbe['content_status'];
        $redirectTargetUrl = $liveProbe['redirect_target_url'];
        $responseTimeMs = $liveProbe['response_time_ms'];
        $detectedTechStack = $liveProbe['detected_tech_stack'];

        $loginStatus = 'na';
        if ($website->check_category === 'live_and_system') {
            if ($liveStatus !== 'online') {
                $loginStatus = 'failed';
            } else {
                $loginCheck = $this->performDummyLoginCheck($website, $targetDisplay);
                $loginStatus = $loginCheck['status'];
                if (isset($loginCheck['total_ms']) && $responseTimeMs !== null) {
                    $responseTimeMs = max($responseTimeMs, $loginCheck['total_ms']);
                }
            }
        } elseif ($website->check_category === 'live_and_indexing') {
            if ($liveStatus !== 'online') {
                $loginStatus = 'failed';
            } else {
                $indexingCheck = $this->performIndexingCheck($website, $targetDisplay);
                $loginStatus = $indexingCheck['status'];
            }
        }

        $isHealthy = $liveStatus === 'online' && $loginStatus !== 'failed';
        $consecutiveFailures = $isHealthy ? 0 : ((int) $website->consecutive_failures + 1);

        $sslInfo = $this->inspectSslCertificate($website->url);

        $updatePayload = [
            'http_status' => $httpStatus,
            'live_status' => $liveStatus,
            'content_status' => $contentStatus,
            'redirect_target_url' => $redirectTargetUrl,
            'login_status' => $loginStatus,
            'response_time_ms' => $responseTimeMs,
            'ssl_expires_at' => $sslInfo['expires_at'],
            'ssl_days_remaining' => $sslInfo['days_remaining'],
            'consecutive_failures' => $consecutiveFailures,
            'last_checked_at' => now(),
        ];

        if (empty($website->tech_stack) && $detectedTechStack !== null) {
            $updatePayload['tech_stack'] = $detectedTechStack;
        }

        $website->update($updatePayload);

        $telemetryStatus = $liveStatus === 'online' && $loginStatus === 'failed'
            ? ($website->check_category === 'live_and_indexing' ? 'indexing_blocked' : 'login_failed')
            : $liveStatus;

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => $targetDisplay,
            'check_category' => $website->check_category,
            'status' => $telemetryStatus,
            'is_healthy' => $isHealthy,
            'http_status' => $httpStatus,
            'login_status' => $loginStatus,
            'response_time_ms' => $responseTimeMs,
            'summary' => $liveProbe['ai_summary'] ?? $this->buildMonitoringSummary($liveStatus, $loginStatus, $httpStatus, $responseTimeMs),
            'details' => [
                'url' => $website->url,
                'content_status' => $contentStatus,
                'redirect_target_url' => $redirectTargetUrl,
                'engine' => (new AiDiagnosisService)->isConfigured() ? (new AiDiagnosisService)->activeProviderLabel() : 'Standard Probe',
            ],
            'checked_at' => now(),
        ]);

        if ($sslInfo['days_remaining'] !== null && $sslInfo['days_remaining'] <= 14 && ! $website->is_maintenance) {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                'category' => 'ssl_expiring',
                'http_code' => 'SSL',
                'response_time_ms' => $responseTimeMs,
                'technical_log' => sprintf(
                    "Target: %s\nSertifikat SSL akan kedaluwarsa dalam %d hari (%s).",
                    $website->url,
                    $sslInfo['days_remaining'],
                    $sslInfo['expires_at']?->format('Y-m-d H:i:s') ?? '-'
                ),
                'detail_summary' => $sslInfo['days_remaining'] <= 0
                    ? 'Sertifikat SSL sudah kedaluwarsa!'
                    : sprintf('Sertifikat SSL kedaluwarsa dalam %d hari', $sslInfo['days_remaining']),
            ]);
        }

        if ($isHealthy) {
            $this->incidentService->resolveTargetIncidents(
                'website',
                $website->id,
                $targetDisplay,
                sprintf('HTTP %s (%d ms)', $httpStatus ?: 200, $responseTimeMs ?? 0)
            );
        } elseif ($liveStatus === 'online' && $loginStatus === 'failed') {
            $this->incidentService->resolveTargetIncidents(
                'website',
                $website->id,
                $targetDisplay,
                null,
                ['website_down', 'redirect_detected'],
                false
            );
        }

        return $website->fresh();
    }

    /**
     * Validate HTML body content for blank pages, suspended/parked pages, or missing keywords.
     *
     * @return array{valid: bool, reason?: string}
     */
    public function validateHtmlContent(string $body, ?string $expectedKeyword = null): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [
                'valid' => false,
                'reason' => 'Halaman mengembalikan HTTP 200 tetapi isi konten HTML kosong (blank page).',
            ];
        }

        $lower = mb_strtolower($trimmed);
        foreach (self::INVALID_CONTENT_SIGNATURES as $signature) {
            if (str_contains($lower, $signature)) {
                return [
                    'valid' => false,
                    'reason' => sprintf('Terdeteksi konten error/parkir/suspended pada halaman ("%s").', $signature),
                ];
            }
        }

        if ($expectedKeyword !== null && trim($expectedKeyword) !== '') {
            $keyword = trim($expectedKeyword);
            if (mb_stripos($trimmed, $keyword) === false) {
                return [
                    'valid' => false,
                    'reason' => sprintf('Kata kunci wajib "%s" tidak ditemukan di konten halaman.', $keyword),
                ];
            }
        }

        return ['valid' => true];
    }

    /**
     * Detect a target URL from HTML <meta http-equiv="refresh"> if present.
     */
    public function extractMetaRefreshUrl(string $body, string $baseUrl): ?string
    {
        if (preg_match('/<meta[^>]+http-equiv=["\']?refresh["\']?[^>]+content=["\'][^"\']*url\s*=\s*([^"\'\s>]+)/i', $body, $matches) === 1) {
            return $this->resolveRedirectUrl($baseUrl, trim($matches[1]));
        }

        if (preg_match('/<meta[^>]+content=["\'][^"\']*url\s*=\s*([^"\'\s>]+)[^>]+http-equiv=["\']?refresh["\']?/i', $body, $matches) === 1) {
            return $this->resolveRedirectUrl($baseUrl, trim($matches[1]));
        }

        return null;
    }

    /**
     * Guess the website tech stack from HTTP response headers and HTML markers.
     *
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function detectTechStack(array $headers, string $body, ?string $url = null): ?string
    {
        if ($url !== null && trim($url) !== '') {
            $aiDetected = (new AiDiagnosisService)->detectTechStackWithAi($url, $headers, $body);
            if ($aiDetected !== null) {
                return $aiDetected;
            }
        }

        $lowerBody = mb_strtolower($body);
        $headerLine = mb_strtolower(json_encode($headers) ?: '');

        if (str_contains($lowerBody, '/wp-content/') || str_contains($lowerBody, '/wp-includes/')) {
            return 'WordPress';
        }

        if (str_contains($lowerBody, '/_next/static') || str_contains($headerLine, 'next.js')) {
            return 'Next.js';
        }

        if (str_contains($headerLine, 'express') || str_contains($headerLine, 'node')) {
            return 'Node.js';
        }

        if (str_contains($headerLine, 'laravel_session') || str_contains($headerLine, 'xsrf-token')) {
            return 'Laravel';
        }

        return null;
    }

    /**
     * Probe target URL for availability, redirect domain integrity, and valid HTML content.
     *
     * @return array{
     *     http_status: int|null,
     *     live_status: string,
     *     content_status: string,
     *     redirect_target_url: string|null,
     *     response_time_ms: int|null,
     *     detected_tech_stack: string|null
     * }
     */
    protected function inspectLiveEndpoint(Website $website, string $targetDisplay): array
    {
        $targetUrl = trim($website->url);
        $expectedHost = $this->normalizeHost($targetUrl);
        $currentUrl = $targetUrl;
        $maxSameHostHops = 4;
        $hop = 0;

        $startNs = hrtime(true);
        $httpStatus = null;
        $liveStatus = 'down';
        $contentStatus = 'down';
        $redirectTargetUrl = null;
        $responseTimeMs = null;
        $detectedTechStack = null;
        $aiSummary = null;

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
                        $contentStatus = 'redirect';
                        $redirectTargetUrl = $resolvedLocation ?: ($locationHeader ?: 'URL tujuan tidak diketahui');

                        $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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

                    $currentUrl = $resolvedLocation;
                    $hop++;

                    if ($hop > $maxSameHostHops) {
                        $liveStatus = 'down';
                        $contentStatus = 'down';

                        $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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
                    $body = (string) $response->body();
                    $metaRefreshUrl = $this->extractMetaRefreshUrl($body, $currentUrl);

                    if ($metaRefreshUrl !== null) {
                        $metaHost = $this->normalizeHost($metaRefreshUrl);
                        if ($metaHost !== '' && $metaHost !== $expectedHost) {
                            $liveStatus = 'redirect';
                            $contentStatus = 'redirect';
                            $redirectTargetUrl = $metaRefreshUrl;

                            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                                'category' => 'redirect_detected',
                                'http_code' => $this->formatHttpCode($httpStatus),
                                'response_time_ms' => $responseTimeMs,
                                'initial_url' => $targetUrl,
                                'redirect_url' => $metaRefreshUrl,
                                'technical_log' => implode("\n", [
                                    sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                                    sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                                    sprintf('Meta Refresh Target: %s', $metaRefreshUrl),
                                    sprintf('Validasi Konten: Gagal (Meta redirect ke domain asing %s)', $metaHost),
                                ]),
                            ]);
                            break;
                        }
                    }

                    $contentCheck = $this->validateHtmlContent($body, $website->expected_keyword);
                    if (! $contentCheck['valid']) {
                        $liveStatus = 'down';
                        $contentStatus = 'invalid';

                        $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                            'category' => 'website_down',
                            'http_code' => $this->formatHttpCode($httpStatus),
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                                sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                                'Validasi Konten: Gagal ('.($contentCheck['reason'] ?? 'Konten halaman tidak valid').')',
                            ]),
                        ]);
                        break;
                    }

                    $semanticScan = ! $website->is_maintenance
                        ? (new AiDiagnosisService)->detectSemanticDefacement($currentUrl, $website->name, $body)
                        : null;

                    if (
                        $semanticScan !== null
                        && ($semanticScan['is_suspicious'] ?? false)
                        && in_array($semanticScan['confidence'] ?? 'low', ['high', 'medium'], true)
                    ) {
                        $liveStatus = 'down';
                        $contentStatus = 'invalid';
                        $aiSummary = (new AiDiagnosisService)->formatDefacementSummary($semanticScan);

                        $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                            'category' => 'content_defaced',
                            'http_code' => $this->formatHttpCode($httpStatus).' (Defaced)',
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                                sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                                sprintf('Deteksi AI Semantik: %s (%s)', strtoupper((string) ($semanticScan['category'] ?? 'defacement')), strtoupper((string) ($semanticScan['confidence'] ?? 'medium'))),
                                'Temuan AI: '.($semanticScan['reason'] ?? 'Konten halaman mencurigakan.'),
                                'Cuplikan Teks: '.($semanticScan['snippet'] ?? '-'),
                            ]),
                            'ai_summary' => $aiSummary,
                        ]);
                        break;
                    }

                    $liveStatus = 'online';
                    $contentStatus = 'valid';
                    $redirectTargetUrl = null;
                    $detectedTechStack = $this->detectTechStack($response->headers(), $body);
                } else {
                    $liveStatus = 'down';
                    $contentStatus = 'down';
                    $redirectTargetUrl = null;

                    $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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
            $contentStatus = 'down';
            $httpStatus = null;
            $redirectTargetUrl = null;

            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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

        return [
            'http_status' => $httpStatus,
            'live_status' => $liveStatus,
            'content_status' => $contentStatus,
            'redirect_target_url' => $redirectTargetUrl,
            'response_time_ms' => $responseTimeMs,
            'detected_tech_stack' => $detectedTechStack,
            'ai_summary' => $aiSummary,
        ];
    }

    /**
     * Run an on-demand AI semantic defacement scan against a website's live HTTP 200 content.
     *
     * @return array{
     *     success: bool,
     *     is_suspicious: bool,
     *     category: string,
     *     confidence: string,
     *     reason: string,
     *     advice: string,
     *     error_log_id: ?int,
     *     message: string
     * }
     */
    public function scanSemanticDefacement(Website $website): array
    {
        $ai = new AiDiagnosisService;
        if (! $ai->isConfigured()) {
            return [
                'success' => false,
                'is_suspicious' => false,
                'category' => 'clean',
                'confidence' => 'low',
                'reason' => '',
                'advice' => '',
                'error_log_id' => null,
                'message' => 'API Key AI belum dikonfigurasi pada file .env server.',
            ];
        }

        $targetUrl = trim((string) $website->url);
        $targetDisplay = parse_url($targetUrl, PHP_URL_HOST) ?: $website->name;
        $startNs = hrtime(true);

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->withOptions([
                    'allow_redirects' => ['max' => 5],
                ])
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media Semantic Guard)',
                    'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
                ])
                ->get($targetUrl);

            $responseTimeMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $httpStatus = $response->status();

            if ($httpStatus < 200 || $httpStatus >= 400) {
                return [
                    'success' => false,
                    'is_suspicious' => false,
                    'category' => 'clean',
                    'confidence' => 'low',
                    'reason' => '',
                    'advice' => '',
                    'error_log_id' => null,
                    'message' => sprintf('Target mengembalikan HTTP %d sehingga konten tidak bisa dipindai AI.', $httpStatus),
                ];
            }

            $body = (string) $response->body();
            $scan = $ai->detectSemanticDefacement($targetUrl, $website->name, $body, forceRefresh: true);
            if ($scan === null) {
                return [
                    'success' => false,
                    'is_suspicious' => false,
                    'category' => 'clean',
                    'confidence' => 'low',
                    'reason' => '',
                    'advice' => '',
                    'error_log_id' => null,
                    'message' => 'Teks halaman terlalu sedikit atau AI sedang gagal merespons.',
                ];
            }

            $isSuspiciousAlert = ($scan['is_suspicious'] ?? false)
                && in_array($scan['confidence'] ?? 'low', ['high', 'medium'], true);

            $errorLogId = null;
            if ($isSuspiciousAlert) {
                $aiSummary = $ai->formatDefacementSummary($scan);
                $log = $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                    'category' => 'content_defaced',
                    'http_code' => $this->formatHttpCode($httpStatus).' (Defaced)',
                    'response_time_ms' => $responseTimeMs,
                    'initial_url' => $targetUrl,
                    'technical_log' => implode("\n", [
                        sprintf('GET %s HTTP/1.1', $this->extractPath($targetUrl)),
                        sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                        sprintf('Deteksi AI Semantik: %s (%s)', strtoupper((string) ($scan['category'] ?? 'defacement')), strtoupper((string) ($scan['confidence'] ?? 'medium'))),
                        'Temuan AI: '.($scan['reason'] ?? 'Konten halaman mencurigakan.'),
                        'Cuplikan Teks: '.($scan['snippet'] ?? '-'),
                    ]),
                    'ai_summary' => $aiSummary,
                ]);
                $errorLogId = $log->id;

                $website->update([
                    'http_status' => $httpStatus,
                    'live_status' => 'down',
                    'content_status' => 'invalid',
                    'response_time_ms' => $responseTimeMs,
                    'last_checked_at' => now(),
                ]);

                return [
                    'success' => true,
                    'is_suspicious' => true,
                    'category' => $scan['category'],
                    'confidence' => $scan['confidence'],
                    'reason' => $scan['reason'],
                    'advice' => $scan['advice'],
                    'error_log_id' => $errorLogId,
                    'message' => sprintf(
                        'Peringatan! AI mendeteksi indikasi %s (%s): %s',
                        strtoupper($scan['category']),
                        strtoupper($scan['confidence']),
                        $scan['reason']
                    ),
                ];
            }

            $this->incidentService->resolveTargetIncidents(
                'website',
                $website->id,
                $targetDisplay,
                'Konten lolos scan AI semantik (Aman)',
                ['content_defaced'],
                false
            );

            $stillHasOtherIncident = ErrorLog::query()
                ->where('target_type', 'website')
                ->where('target_id', $website->id)
                ->where('status', 'unresolved')
                ->whereIn('category', ['website_down', 'redirect_detected'])
                ->exists();

            if (! $stillHasOtherIncident) {
                $website->update([
                    'http_status' => $httpStatus,
                    'live_status' => 'online',
                    'content_status' => 'valid',
                    'response_time_ms' => $responseTimeMs,
                    'consecutive_failures' => 0,
                    'last_checked_at' => now(),
                ]);
            }

            return [
                'success' => true,
                'is_suspicious' => false,
                'category' => $scan['category'],
                'confidence' => $scan['confidence'],
                'reason' => $scan['reason'],
                'advice' => $scan['advice'],
                'error_log_id' => null,
                'message' => 'Konten Aman — AI tidak menemukan indikasi judi, phishing, atau defacement: '.$scan['reason'],
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'is_suspicious' => false,
                'category' => 'clean',
                'confidence' => 'low',
                'reason' => '',
                'advice' => '',
                'error_log_id' => null,
                'message' => 'Gagal mengakses website target: '.$this->cleanExceptionMessage($e->getMessage()),
            ];
        }
    }

    /**
     * Execute automated POST request against the website's login/register endpoint using
     * the stored dummy monitoring credentials.
     *
     * @return array{status: string, total_ms?: int}
     */
    protected function performDummyLoginCheck(Website $website, string $targetDisplay): array
    {
        $endpoint = trim((string) $website->login_endpoint_url);
        if ($endpoint === '') {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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
                'password' => $website->safeDummyPassword(),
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
                || (! empty($json['errors']) && is_array($json['errors']))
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

            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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

            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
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

    protected function buildMonitoringSummary(
        string $liveStatus,
        string $loginStatus,
        ?int $httpStatus,
        ?int $responseTimeMs
    ): string {
        if ($liveStatus === 'redirect') {
            return 'Terdeteksi redirect ke URL asing';
        }

        if ($liveStatus === 'down') {
            return $httpStatus ? sprintf('Website bermasalah (HTTP %d)', $httpStatus) : 'Website tidak dapat diakses';
        }

        if ($loginStatus === 'failed') {
            return 'Halaman aktif tetapi simulasi login gagal';
        }

        return sprintf(
            'Website normal (HTTP %d • %d ms)%s',
            $httpStatus ?: 200,
            $responseTimeMs ?? 0,
            $loginStatus === 'success' ? ' • Login OK' : ''
        );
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

    /**
     * Inspect SSL certificate expiration for HTTPS URLs.
     *
     * @return array{expires_at: Carbon|null, days_remaining: int|null}
     */
    protected function inspectSslCertificate(string $url): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);

        if ($scheme !== 'https' || ! is_string($host) || $host === '') {
            return ['expires_at' => null, 'days_remaining' => null];
        }

        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);

        try {
            $context = stream_context_create([
                'ssl' => [
                    'capture_peer_cert' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'SNI_enabled' => true,
                ],
            ]);

            $client = @stream_socket_client(
                sprintf('ssl://%s:%d', $host, $port),
                $errno,
                $errstr,
                5,
                STREAM_CLIENT_CONNECT,
                $context
            );

            if (! is_resource($client)) {
                return ['expires_at' => null, 'days_remaining' => null];
            }

            $params = stream_context_get_params($client);
            fclose($client);

            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if (! $cert) {
                return ['expires_at' => null, 'days_remaining' => null];
            }

            $parsed = openssl_x509_parse($cert);
            $validTo = $parsed['validTo_time_t'] ?? null;

            if (! is_int($validTo)) {
                return ['expires_at' => null, 'days_remaining' => null];
            }

            $expiresAt = Carbon::createFromTimestamp($validTo);
            $daysRemaining = (int) now()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay(), false);

            return [
                'expires_at' => $expiresAt,
                'days_remaining' => $daysRemaining,
            ];
        } catch (Throwable) {
            return ['expires_at' => null, 'days_remaining' => null];
        }
    }

    /**
     * Inspect whether a website allows search engine indexing (X-Robots-Tag, meta robots, robots.txt).
     *
     * @return array{status: string, issues: array<int, string>}
     */
    protected function performIndexingCheck(Website $website, string $targetDisplay): array
    {
        $issues = [];
        $robotsAllowed = true;
        $metaRobots = null;
        $startNs = hrtime(true);

        try {
            $response = Http::timeout(8)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media Indexing Probe)',
                    'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
                ])
                ->get($website->url);

            $xRobots = strtolower((string) $response->header('X-Robots-Tag'));
            if ($xRobots !== '') {
                $metaRobots = 'X-Robots-Tag: '.trim((string) $response->header('X-Robots-Tag'));
                if (str_contains($xRobots, 'noindex') || preg_match('/\bnone\b/', $xRobots) === 1) {
                    $issues[] = 'Header HTTP X-Robots-Tag mengandung noindex/none ('.$response->header('X-Robots-Tag').')';
                }
            }

            $html = (string) $response->body();
            if ($html !== '' && preg_match_all('/<meta\b[^>]*>/i', $html, $metaMatches)) {
                foreach ($metaMatches[0] as $metaTag) {
                    if (preg_match('/name\s*=\s*["\']?(robots|googlebot)["\']?/i', $metaTag) === 1
                        && preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $metaTag, $contentMatch) === 1) {
                        $metaRobots = $metaRobots ? $metaRobots.' | '.trim($contentMatch[1]) : trim($contentMatch[1]);
                        $contentVal = strtolower($contentMatch[1]);
                        if (str_contains($contentVal, 'noindex') || preg_match('/\bnone\b/', $contentVal) === 1) {
                            $issues[] = 'Tag <meta name="robots"> mengandung noindex/none ('.$contentMatch[1].')';
                            break;
                        }
                    }
                }
            }

            $parsedUrl = parse_url($website->url);
            if (! empty($parsedUrl['scheme']) && ! empty($parsedUrl['host'])) {
                $port = isset($parsedUrl['port']) ? ':'.$parsedUrl['port'] : '';
                $robotsUrl = $parsedUrl['scheme'].'://'.$parsedUrl['host'].$port.'/robots.txt';

                try {
                    $robotsResponse = Http::timeout(5)
                        ->connectTimeout(3)
                        ->withoutVerifying()
                        ->get($robotsUrl);

                    if ($robotsResponse->successful()) {
                        $robotsBody = (string) $robotsResponse->body();
                        $inGlobalAgent = false;
                        foreach (preg_split('/\r\n|\r|\n/', $robotsBody) ?: [] as $line) {
                            $clean = trim(preg_replace('/#.*$/', '', $line) ?? '');
                            if ($clean === '') {
                                continue;
                            }
                            if (preg_match('/^user-agent\s*:\s*(.+)$/i', $clean, $uaMatch) === 1) {
                                $ua = strtolower(trim($uaMatch[1]));
                                $inGlobalAgent = ($ua === '*' || str_contains($ua, 'googlebot'));

                                continue;
                            }
                            if ($inGlobalAgent && preg_match('/^disallow\s*:\s*\/\s*$/i', $clean) === 1) {
                                $robotsAllowed = false;
                                $issues[] = 'File robots.txt memblokir seluruh indexing (Disallow: /)';
                                break;
                            }
                        }
                    }
                } catch (Throwable) {
                    // robots.txt opsional; abaikan jika tidak dapat diakses
                }
            }
        } catch (Throwable) {
            return ['status' => 'failed', 'issues' => ['Gagal memeriksa status indexing halaman.']];
        }

        $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        $website->update([
            'robots_txt_allowed' => $robotsAllowed,
            'meta_robots' => $metaRobots ?? 'index, follow',
            'seo_issues' => $issues,
            'seo_checked_at' => now(),
        ]);

        if ($issues !== []) {
            if (! $website->is_maintenance) {
                $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                    'category' => 'indexing_blocked',
                    'http_code' => 'NOINDEX',
                    'response_time_ms' => $elapsedMs,
                    'initial_url' => $website->url,
                    'redirect_url' => null,
                    'technical_log' => implode("\n", array_merge(
                        ['Target: '.$website->url, 'Pemeriksaan Indexing Mesin Pencari mendeteksi pemblokiran:'],
                        array_map(fn (string $issue): string => '- '.$issue, $issues)
                    )),
                ]);
            }

            return ['status' => 'failed', 'issues' => $issues];
        }

        return ['status' => 'success', 'issues' => []];
    }

    /**
     * Perform a quick HTTP fetch to auto-detect a website's tech stack (AI + heuristic fallback) on save.
     */
    public function detectTechStackForUrl(string $url): ?string
    {
        try {
            $response = Http::timeout(6)
                ->connectTimeout(4)
                ->withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media Tech Probe)',
                    'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
                ])
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            return $this->detectTechStack($response->headers(), (string) $response->body(), $url);
        } catch (Throwable) {
            return null;
        }
    }
}
