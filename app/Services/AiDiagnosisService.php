<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiDiagnosisService
{
    private const DEFAULT_DEEPSEEK_URL = 'https://api.deepseek.com/v1/chat/completions';

    private const DEFAULT_MODEL = 'deepseek-chat';

    public function isConfigured(): bool
    {
        return (bool) config('services.ai.enabled', true)
            && trim((string) config('services.ai.api_key', '')) !== '';
    }

    public function activeProviderLabel(): string
    {
        $model = trim((string) config('services.ai.model', self::DEFAULT_MODEL));
        if ($model !== '' && ! str_contains(strtolower($model), 'deepseek')) {
            return 'AI ('.$model.')';
        }

        return 'AI DeepSeek';
    }

    /**
     * Analyze an incident using DeepSeek AI with deduplicated caching to minimize token usage.
     *
     * @return array{success: bool, cached: bool, summary: ?string, message: string}
     */
    public function analyzeIncident(ErrorLog $log, bool $forceRefresh = false): array
    {
        if (! $forceRefresh && is_string($log->ai_summary) && trim($log->ai_summary) !== '') {
            return [
                'success' => true,
                'cached' => true,
                'summary' => trim($log->ai_summary),
                'message' => 'Menggunakan hasil analisa AI yang sudah tersimpan.',
            ];
        }

        if (! config('services.ai.enabled', true)) {
            return [
                'success' => false,
                'cached' => false,
                'summary' => null,
                'message' => 'Fitur analisa AI sedang dinonaktifkan.',
            ];
        }

        $apiKey = trim((string) config('services.ai.api_key', ''));
        if ($apiKey === '') {
            return [
                'success' => false,
                'cached' => false,
                'summary' => null,
                'message' => 'AI_API_KEY belum dikonfigurasi pada file .env.',
            ];
        }

        // Deduplicate identical error signatures in cache for 6 hours to save tokens
        $cacheKey = 'ai:incident:'.sha1(implode('|', [
            (string) $log->target_type,
            (string) $log->category,
            (string) $log->http_code,
            mb_substr(trim((string) $log->technical_log), 0, 500),
        ]));

        if (! $forceRefresh) {
            $cachedSummary = Cache::get($cacheKey);
            if (is_string($cachedSummary) && trim($cachedSummary) !== '') {
                $log->update([
                    'ai_summary' => $cachedSummary,
                    'ai_analyzed_at' => now(),
                ]);

                return [
                    'success' => true,
                    'cached' => true,
                    'summary' => $cachedSummary,
                    'message' => 'Menggunakan diagnosa AI DeepSeek dari cache (hemat token).',
                ];
            }
        }

        $model = trim((string) config('services.ai.model', self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;
        $timeout = max(5, (int) config('services.ai.timeout', 15));
        $prompt = $this->buildPrompt($log);

        try {
            $summary = $this->requestDeepSeek($apiKey, $model, $prompt, $timeout, maxTokens: 280);

            if ($summary === null || trim($summary) === '') {
                return [
                    'success' => false,
                    'cached' => false,
                    'summary' => null,
                    'message' => 'AI DeepSeek tidak mengembalikan teks diagnosa.',
                ];
            }

            $cleanSummary = $this->normalizeSummary($summary);
            $log->update([
                'ai_summary' => $cleanSummary,
                'ai_analyzed_at' => now(),
            ]);

            Cache::put($cacheKey, $cleanSummary, now()->addHours(6));

            return [
                'success' => true,
                'cached' => false,
                'summary' => $cleanSummary,
                'message' => 'Analisa AI DeepSeek berhasil dibuat dan disimpan.',
            ];
        } catch (Throwable $e) {
            Log::warning('AI DeepSeek diagnosis failed for error log #'.$log->id.': '.$e->getMessage());

            return [
                'success' => false,
                'cached' => false,
                'summary' => null,
                'message' => 'Gagal menghubungi API DeepSeek: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Use DeepSeek AI to auto-detect a website's tech stack (cached 24h per host, minimal tokens).
     *
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function detectTechStackWithAi(string $url, array $headers, string $htmlBody): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: $url));
        $cacheKey = 'ai:techstack:'.sha1($host);
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);

            return is_string($cached) && $cached !== '' ? $cached : null;
        }

        $apiKey = trim((string) config('services.ai.api_key', ''));
        $model = trim((string) config('services.ai.model', self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;
        $timeout = min(8, max(4, (int) config('services.ai.timeout', 8)));

        $interestingHeaders = [];
        foreach ($headers as $key => $val) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, ['server', 'x-powered-by', 'x-generator', 'x-vercel-id', 'x-nextjs-cache', 'x-drupal-cache', 'cf-ray', 'set-cookie'], true)) {
                $strVal = is_array($val) ? implode('; ', $val) : (string) $val;
                if ($lowerKey === 'set-cookie') {
                    preg_match_all('/(?:^|;\s*)([a-zA-Z0-9_\-]+)=/', $strVal, $m);
                    $strVal = implode(', ', array_unique($m[1] ?? []));
                }
                if ($strVal !== '') {
                    $interestingHeaders[] = $key.': '.mb_substr($strVal, 0, 120);
                }
            }
        }

        $headSnippet = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $htmlBody, $headMatch) === 1
            ? $headMatch[1]
            : $htmlBody;
        $headSnippet = trim(preg_replace('/\s+/', ' ', strip_tags($headSnippet, '<meta><link><script>')) ?? '');
        $headSnippet = mb_substr($headSnippet, 0, 900);

        $prompt = implode("\n", [
            'Identifikasi tech stack utama website berikut. Balas HANYA nama singkat (maks 3 kata, tanpa penjelasan/tanda baca) atau UNKNOWN.',
            'URL: '.$url,
            'Headers: '.($interestingHeaders !== [] ? implode(' | ', $interestingHeaders) : '-'),
            'HTML: '.($headSnippet !== '' ? $headSnippet : '-'),
        ]);

        try {
            $raw = $this->requestDeepSeek($apiKey, $model, $prompt, $timeout, maxTokens: 24);

            if (! is_string($raw)) {
                return null;
            }

            $clean = trim(str_replace(["\r", "\n", '"', "'", '`', '*'], ' ', $raw));
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '', " .:-");

            if ($clean === '' || strtoupper($clean) === 'UNKNOWN' || mb_strlen($clean) > 60) {
                Cache::put($cacheKey, '', now()->addHours(6));

                return null;
            }

            Cache::put($cacheKey, $clean, now()->addHours(24));

            return $clean;
        } catch (Throwable $e) {
            Log::debug('AI DeepSeek tech stack detection failed for '.$url.': '.$e->getMessage());

            return null;
        }
    }

    /**
     * Evaluate a live website check using DeepSeek AI (cached 10m per input signature).
     *
     * @param  array<string, array<int, string>|string>  $headers
     * @return array{is_healthy: bool, tech_stack: ?string, summary: string, issue: ?string}|null
     */
    public function analyzeWebCheck(
        string $url,
        ?int $httpStatus,
        array $headers,
        string $htmlBody,
        ?string $redirectUrl = null,
        ?int $responseTimeMs = null
    ): ?array {
        if (! $this->isConfigured()) {
            return null;
        }

        $snippet = trim(preg_replace('/\s+/', ' ', mb_substr($htmlBody, 0, 900)) ?? '');
        $headerSummary = [];
        foreach ($headers as $key => $val) {
            $lower = strtolower((string) $key);
            if (in_array($lower, ['server', 'x-powered-by', 'x-generator', 'content-type', 'location', 'x-robots-tag'], true)) {
                $headerSummary[] = $key.': '.mb_substr(is_array($val) ? implode('; ', $val) : (string) $val, 0, 100);
            }
        }

        $cacheKey = 'ai:webcheck:'.sha1($url.'|'.$httpStatus.'|'.$redirectUrl.'|'.mb_substr($snippet, 0, 300));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $prompt = implode("\n", [
            'Analisa hasil cek HTTP website ini. Balas HANYA JSON valid tanpa markdown:',
            '{"is_healthy":true/false,"tech_stack":"nama singkat/null","summary":"1 kalimat ID","issue":"singkat/null"}',
            'URL: '.$url.' | HTTP: '.($httpStatus ?? 'Error').' | RT: '.($responseTimeMs ?? '-').'ms | Redirect: '.($redirectUrl ?: '-'),
            'Headers: '.($headerSummary !== [] ? implode(' | ', $headerSummary) : '-'),
            'HTML: '.($snippet !== '' ? $snippet : '-'),
        ]);

        $decoded = $this->requestJsonFromDeepSeek($prompt, timeout: 8, maxTokens: 160);
        if (! is_array($decoded)) {
            return null;
        }

        $techStack = isset($decoded['tech_stack']) && is_string($decoded['tech_stack']) && trim($decoded['tech_stack']) !== '' && strtoupper(trim($decoded['tech_stack'])) !== 'UNKNOWN'
            ? mb_substr(trim($decoded['tech_stack']), 0, 60)
            : null;

        $result = [
            'is_healthy' => (bool) ($decoded['is_healthy'] ?? ($httpStatus === 200)),
            'tech_stack' => $techStack,
            'summary' => trim((string) ($decoded['summary'] ?? '')),
            'issue' => isset($decoded['issue']) && is_string($decoded['issue']) && trim($decoded['issue']) !== '' ? trim($decoded['issue']) : null,
        ];

        Cache::put($cacheKey, $result, now()->addMinutes(10));

        return $result;
    }

    /**
     * Evaluate VPS resource metrics using DeepSeek AI (only calls AI when near/above threshold to save tokens).
     *
     * @return array{status: string, summary: string, recommendation: ?string}|null
     */
    public function analyzeVpsCheck(
        string $name,
        string $ip,
        float $cpu,
        float $ram,
        float $disk,
        int $threshold,
        ?string $uptime = null
    ): ?array {
        if (! $this->isConfigured()) {
            return null;
        }

        $maxUsage = max($cpu, $ram, $disk);
        // Hemat token: jika kondisi aman jauh di bawah threshold, tidak perlu memanggil API AI
        if ($maxUsage < max(0, $threshold - 10)) {
            return [
                'status' => 'aman',
                'summary' => sprintf('Resource normal (CPU %.1f%%, RAM %.1f%%, Disk %.1f%%).', $cpu, $ram, $disk),
                'recommendation' => null,
            ];
        }

        $cacheKey = 'ai:vpscheck:'.sha1(sprintf('%s|%.0f|%.0f|%.0f|%d', $ip, $cpu, $ram, $disk, $threshold));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $prompt = implode("\n", [
            'Analisa metrik VPS berikut. Balas HANYA JSON valid tanpa markdown:',
            '{"status":"aman|warning|penuh","summary":"1 kalimat ID","recommendation":"saran singkat/null"}',
            sprintf('Server: %s (%s) | CPU %.1f%% | RAM %.1f%% | Disk %.1f%% | Ambang %d%% | Uptime %s', $name, $ip, $cpu, $ram, $disk, $threshold, $uptime ?: '-'),
        ]);

        $decoded = $this->requestJsonFromDeepSeek($prompt, timeout: 8, maxTokens: 150);
        if (! is_array($decoded)) {
            return null;
        }

        $status = strtolower(trim((string) ($decoded['status'] ?? '')));
        if (! in_array($status, ['aman', 'warning', 'penuh'], true)) {
            $status = $maxUsage >= $threshold ? 'penuh' : 'warning';
        }

        $result = [
            'status' => $status,
            'summary' => trim((string) ($decoded['summary'] ?? '')),
            'recommendation' => isset($decoded['recommendation']) && is_string($decoded['recommendation']) && trim($decoded['recommendation']) !== ''
                ? trim($decoded['recommendation'])
                : null,
        ];

        Cache::put($cacheKey, $result, now()->addMinutes(15));

        return $result;
    }

    /**
     * Evaluate SEO & Live Indexing signals using DeepSeek AI (cached 30m per signal hash).
     *
     * @param  array<string, mixed>  $signals
     * @return array{is_healthy: bool, issues: array<int, string>, summary: string}|null
     */
    public function analyzeSeoCheck(string $url, array $signals): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $encodedSignals = json_encode($signals, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $cacheKey = 'ai:seocheck:'.sha1($url.'|'.$encodedSignals);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $prompt = implode("\n", [
            'Analisa data audit SEO & indexing berikut. Balas HANYA JSON valid tanpa markdown:',
            '{"is_healthy":true/false,"issues":["masalah singkat ID"],"summary":"1 kalimat ID"}',
            'URL: '.$url,
            'Data: '.mb_substr($encodedSignals, 0, 900),
        ]);

        $decoded = $this->requestJsonFromDeepSeek($prompt, timeout: 8, maxTokens: 180);
        if (! is_array($decoded)) {
            return null;
        }

        $issues = [];
        if (isset($decoded['issues']) && is_array($decoded['issues'])) {
            foreach ($decoded['issues'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $issues[] = trim($item);
                }
            }
        }

        $result = [
            'is_healthy' => (bool) ($decoded['is_healthy'] ?? ($issues === [])),
            'issues' => array_slice($issues, 0, 5),
            'summary' => trim((string) ($decoded['summary'] ?? '')),
        ];

        Cache::put($cacheKey, $result, now()->addMinutes(30));

        return $result;
    }

    /**
     * Build a concise single-snippet version of the AI summary suitable for WhatsApp alerts.
     */
    public function formatForWhatsapp(?string $summary, int $maxLength = 420): ?string
    {
        if (! is_string($summary) || trim($summary) === '') {
            return null;
        }

        $clean = trim(preg_replace("/\n{3,}/", "\n\n", $summary) ?? $summary);

        if (mb_strlen($clean) <= $maxLength) {
            return $clean;
        }

        return rtrim(mb_substr($clean, 0, $maxLength - 3)).'...';
    }

    /**
     * Build a compact, token-efficient Indonesian diagnostic prompt from ErrorLog and recent telemetry.
     */
    public function buildPrompt(ErrorLog $log): string
    {
        $recentLogs = $this->fetchRecentTelemetry($log);
        $technicalLog = mb_substr(trim((string) ($log->technical_log ?: 'Tidak ada log teknis.')), 0, 900);

        $contextLines = [
            sprintf('Target: %s (%s) | Kategori: %s | HTTP: %s | RT: %s | Freq: %dx',
                $log->target_name ?: '-',
                strtoupper((string) $log->target_type),
                $log->category ?: '-',
                $log->http_code ?: 'N/A',
                $log->response_time_ms !== null ? $log->response_time_ms.'ms' : 'N/A',
                $log->occurrence_count ?? 1
            ),
            'URL: '.($log->initial_url ?: '-').($log->redirect_url ? ' -> '.$log->redirect_url : ''),
            'Log Teknis:',
            $technicalLog,
        ];

        if ($recentLogs !== []) {
            $contextLines[] = 'Riwayat Terakhir:';
            foreach ($recentLogs as $entry) {
                $contextLines[] = '- '.$entry;
            }
        }

        return implode("\n", [
            'Analisa insiden monitoring berikut secara ringkas dalam Bahasa Indonesia (plain text, tanpa markdown).',
            'Format WAJIB:',
            'Penyebab Kemungkinan:',
            '<1-2 kalimat singkat>',
            '',
            'Langkah Perbaikan Cepat:',
            '1. <langkah 1>',
            '2. <langkah 2>',
            '3. <langkah 3 jika perlu>',
            '',
            implode("\n", $contextLines),
        ]);
    }

    /**
     * Fetch up to 3 recent monitoring telemetry entries to keep prompt tokens compact.
     *
     * @return array<int, string>
     */
    protected function fetchRecentTelemetry(ErrorLog $log): array
    {
        if ($log->target_id === null || empty($log->target_type)) {
            return [];
        }

        return MonitoringLog::query()
            ->where('target_type', $log->target_type)
            ->where('target_id', $log->target_id)
            ->orderByDesc('checked_at')
            ->limit(3)
            ->get()
            ->map(function (MonitoringLog $item): string {
                $time = $item->checked_at?->copy()->timezone('Asia/Jakarta')->format('d/m H:i') ?? '-';
                $health = $item->is_healthy ? 'OK' : 'ERR';

                return sprintf('[%s %s] %s', $time, $health, mb_substr((string) ($item->summary ?: $item->status), 0, 90));
            })
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function requestJsonFromDeepSeek(string $prompt, int $timeout = 8, int $maxTokens = 180): ?array
    {
        $apiKey = trim((string) config('services.ai.api_key', ''));
        if ($apiKey === '') {
            return null;
        }

        $model = trim((string) config('services.ai.model', self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;

        try {
            $raw = $this->requestDeepSeek(
                $apiKey,
                $model,
                $prompt,
                min($timeout, max(4, (int) config('services.ai.timeout', 15))),
                $maxTokens
            );

            if (! is_string($raw) || trim($raw) === '') {
                return null;
            }

            $cleaned = trim($raw);
            if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $cleaned, $m) === 1) {
                $cleaned = $m[1];
            } elseif (preg_match('/(\{.*\})/s', $cleaned, $m) === 1) {
                $cleaned = $m[1];
            }

            $decoded = json_decode($cleaned, true);

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable $e) {
            Log::debug('AI DeepSeek structured check failed: '.$e->getMessage());

            return null;
        }
    }

    protected function requestDeepSeek(
        string $apiKey,
        string $model,
        string $prompt,
        int $timeout,
        int $maxTokens = 280
    ): ?string {
        $configuredBase = trim((string) config('services.ai.base_url', ''));
        if ($configuredBase === '') {
            $endpoint = self::DEFAULT_DEEPSEEK_URL;
        } else {
            $trimmedBase = rtrim($configuredBase, '/');
            $endpoint = str_ends_with($trimmedBase, '/chat/completions')
                ? $trimmedBase
                : $trimmedBase.'/chat/completions';
        }

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->withToken($apiKey)
            ->post($endpoint, [
                'model' => $model !== '' ? $model : self::DEFAULT_MODEL,
                'temperature' => 0.15,
                'max_tokens' => $maxTokens,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'AI Incident Analyst PT Ardata Media. Jawab padat, teknis, Bahasa Indonesia.',
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt,
                    ],
                ],
            ]);

        if (! $response->successful()) {
            $apiMessage = $response->json('error.message');
            throw new \RuntimeException($apiMessage ?: 'DeepSeek API HTTP '.$response->status());
        }

        $content = $response->json('choices.0.message.content');

        return is_string($content) ? $content : null;
    }

    protected function normalizeSummary(string $summary): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($summary));
        $normalized = preg_replace('/\*\*(.*?)\*\*/', '$1', $normalized) ?? $normalized;

        return trim($normalized);
    }
}
