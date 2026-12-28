<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\Website;
use App\Support\MonitorHttp;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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
        protected IncidentService $incidentService,
        protected ?int $liveRetryDelaySeconds = null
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
     * @return array{checked: int, skipped: int, healthy: int, incidents: int, resolved: int, budget_reached: bool}
     */
    public function checkDue(bool $force = false, ?int $maxSeconds = null): array
    {
        $websites = Website::query()
            ->active()
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('last_checked_at')
            ->orderBy('id')
            ->get();

        $summary = [
            'checked' => 0,
            'skipped' => 0,
            'healthy' => 0,
            'incidents' => 0,
            'resolved' => 0,
            'budget_reached' => false,
        ];

        $now = now();
        $deadline = $maxSeconds !== null && $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;

        foreach ($websites as $website) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $summary['budget_reached'] = true;
                break;
            }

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
            'summary' => Str::limit((string) ($liveProbe['ai_summary'] ?? $this->buildMonitoringSummary($liveStatus, $loginStatus, $httpStatus, $responseTimeMs)), 250),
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
        $result = $this->probeLiveEndpointOnce($website, $targetDisplay);

        if ($result['live_status'] === 'down') {
            $delay = $this->resolveLiveRetryDelaySeconds();
            if ($delay > 0) {
                sleep($delay);
            }

            $retryResult = $this->probeLiveEndpointOnce($website, $targetDisplay);
            $result = $retryResult;

            if ($result['live_status'] === 'down' && is_array($result['pending_incident'])) {
                $existingLog = (string) ($result['pending_incident']['technical_log'] ?? '');
                $result['pending_incident']['technical_log'] = trim($existingLog."\nVerifikasi Ulang: Tetap gagal setelah jeda 10 detik (timeout 15 detik/percobaan).");
            }
        }

        if (is_array($result['pending_incident'])) {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, $result['pending_incident']);
        }

        unset($result['pending_incident']);

        return $result;
    }

    protected function resolveLiveRetryDelaySeconds(): int
    {
        if ($this->liveRetryDelaySeconds !== null) {
            return max(0, $this->liveRetryDelaySeconds);
        }

        return app()->runningUnitTests() ? 0 : 10;
    }

    /**
     * Execute a single live HTTP probe (15s timeout) without committing incident side effects.
     *
     * @return array{
     *     http_status: int|null,
     *     live_status: string,
     *     content_status: string,
     *     redirect_target_url: string|null,
     *     response_time_ms: int|null,
     *     detected_tech_stack: string|null,
     *     ai_summary: string|null,
     *     pending_incident: array<string, mixed>|null
     * }
     */
    protected function probeLiveEndpointOnce(Website $website, string $targetDisplay): array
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
        $pendingIncident = null;

        try {
            while ($hop <= $maxSameHostHops) {
                $response = MonitorHttp::browser(15, 10)
                    ->withoutRedirecting()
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

                        $pendingIncident = [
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
                        ];
                        break;
                    }

                    $currentUrl = $resolvedLocation;
                    $hop++;

                    if ($hop > $maxSameHostHops) {
                        $liveStatus = 'down';
                        $contentStatus = 'down';

                        $pendingIncident = [
                            'category' => 'website_down',
                            'http_code' => $this->formatHttpCode($httpStatus),
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($targetUrl)),
                                'Batas pengalihan internal terlampaui (> 4 redirect beruntun).',
                                'Validasi Ketersediaan: Gagal (Terdeteksi redirect loop)',
                            ]),
                        ];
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

                            $pendingIncident = [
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
                            ];
                            break;
                        }
                    }

                    $contentCheck = $this->validateHtmlContent($body, $website->expected_keyword);
                    if (! $contentCheck['valid']) {
                        $liveStatus = 'down';
                        $contentStatus = 'invalid';
                        $detectedTechStack = $this->detectTechStack($response->headers(), $body) ?? 'HTML Static';

                        $pendingIncident = [
                            'category' => 'website_down',
                            'http_code' => $this->formatHttpCode($httpStatus),
                            'response_time_ms' => $responseTimeMs,
                            'initial_url' => $targetUrl,
                            'technical_log' => implode("\n", [
                                sprintf('GET %s HTTP/1.1', $this->extractPath($currentUrl)),
                                sprintf('HTTP/1.1 %s', $this->formatHttpCode($httpStatus)),
                                'Validasi Konten: Gagal ('.($contentCheck['reason'] ?? 'Konten halaman tidak valid').')',
                            ]),
                        ];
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

                        $pendingIncident = [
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
                        ];
                        break;
                    }

                    $liveStatus = 'online';
                    $contentStatus = 'valid';
                    $redirectTargetUrl = null;
                    $detectedTechStack = $this->detectTechStack($response->headers(), $body);
                    if (empty($website->tech_stack) && $detectedTechStack === null) {
                        $detectedTechStack = (new AiDiagnosisService)->detectTechStackWithAi(
                            $website->url,
                            $response->headers(),
                            $body
                        ) ?? 'HTML Static';
                    }
                } else {
                    $liveStatus = 'down';
                    $contentStatus = 'down';
                    $redirectTargetUrl = null;

                    $pendingIncident = [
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
                    ];
                }

                break;
            }
        } catch (Throwable $e) {
            $responseTimeMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $liveStatus = 'down';
            $contentStatus = 'down';
            $httpStatus = null;
            $redirectTargetUrl = null;

            $pendingIncident = [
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
            ];
        }

        return [
            'http_status' => $httpStatus,
            'live_status' => $liveStatus,
            'content_status' => $contentStatus,
            'redirect_target_url' => $redirectTargetUrl,
            'response_time_ms' => $responseTimeMs,
            'detected_tech_stack' => $detectedTechStack,
            'ai_summary' => $aiSummary,
            'pending_incident' => $pendingIncident,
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
            $response = MonitorHttp::browser(10, 5)
                ->withOptions([
                    'allow_redirects' => ['max' => 5],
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

            $response = MonitorHttp::json(12, 7)
                ->withoutRedirecting()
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
     * Inspect website technical SEO & Live Google Indexing via SeoIndexingService
     * (GSC URL Inspection API / Serper SERP API + full technical pre-audit).
     *
     * @return array{status: string, issues: array<int, string>}
     */
    protected function performIndexingCheck(Website $website, string $targetDisplay): array
    {
        $checked = app(SeoIndexingService::class)->checkWebsite($website);
        $issues = is_array($checked->seo_issues) ? $checked->seo_issues : [];

        return [
            'status' => $checked->login_status === 'failed' ? 'failed' : 'success',
            'issues' => $issues,
        ];
    }

    /**
     * Perform a quick HTTP fetch to auto-detect a website's tech stack (AI + heuristic fallback) on save.
     */
    public function detectTechStackForUrl(string $url): ?string
    {
        try {
            $probeUrl = MonitorHttp::deriveContentHomepageUrl($url);
            $response = MonitorHttp::browser(6, 4)->get($probeUrl);

            if (! $response->successful()) {
                return null;
            }

            return $this->detectTechStack($response->headers(), (string) $response->body(), $probeUrl);
        } catch (Throwable) {
            return null;
        }
    }
}
