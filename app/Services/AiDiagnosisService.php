<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use App\Models\VpsServer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiDiagnosisService
{
    private const DEFAULT_DEEPSEEK_URL = 'https://api.deepseek.com/v1/chat/completions';

    private const DEFAULT_MODEL = 'deepseek-chat';

    protected ?string $lastStructuredError = null;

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
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '', ' .:-');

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
     * Detect semantic web defacement or spam/gambling/phishing injection on HTTP 200 HTML pages.
     * Results are cached by URL + SHA1 of sanitized visible text to avoid redundant token usage.
     *
     * @return array{
     *     is_suspicious: bool,
     *     category: string,
     *     confidence: string,
     *     reason: string,
     *     advice: string,
     *     snippet: string,
     *     cached: bool
     * }|null
     */
    public function detectSemanticDefacement(
        string $url,
        string $siteName,
        string $htmlBody,
        bool $forceRefresh = false
    ): ?array {
        if (! $this->isConfigured()) {
            return null;
        }

        $visibleText = $this->extractVisibleText($htmlBody);
        if (mb_strlen($visibleText) < 20) {
            return null;
        }

        $snippet = mb_substr($visibleText, 0, 1100);
        $cacheKey = 'ai:semantic-defacement:'.sha1($url.'|'.$snippet);

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;

                return $cached;
            }
        }

        $prompt = implode("\n", [
            'Kamu adalah Security Analyst PT Ardata Media. Analisa cuplikan teks halaman web (HTTP 200 OK) berikut untuk mendeteksi DEFACEMENT / INJEKSI KONTEN ILEGAL secara semantik.',
            'Nama Situs Resmi: '.$siteName,
            'URL Target: '.$url,
            '',
            'Klasifikasi yang dicari:',
            '- "judi_slot": promosi judi online, slot, gacor, togel, toto, maxwin, casino, betting yang tersisip di halaman resmi/instansi/bisnis',
            '- "phishing": penipuan login palsu, klaim hadiah mencurigakan, crypto drainer, atau formulir pencurian kredensial',
            '- "deface": halaman diambil alih peretas ("Hacked by", pesan defacer, tulisan peretasan)',
            '- "spam_injection": injeksi artikel spam, obat terlarang, atau konten tidak pantas yang merusak reputasi situs',
            '- "clean": konten wajar sesuai situs perusahaan/instansi/landing page normal (termasuk e-commerce/berita/profil resmi)',
            '',
            'Balas HANYA dengan JSON valid persis format ini (tanpa markdown):',
            '{"is_suspicious":false,"category":"clean","confidence":"high","reason":"Ringkasan 1-2 kalimat Bahasa Indonesia mengapa aman atau mencurigakan","advice":"1 kalimat langkah cepat tim IT jika mencurigakan, atau kosong jika aman"}',
            '',
            'Cuplikan teks halaman:',
            $snippet,
        ]);

        $decoded = $this->requestJsonFromDeepSeek($prompt, timeout: 12, maxTokens: 380);
        if (! is_array($decoded)) {
            return null;
        }

        $allowedCategories = ['clean', 'judi_slot', 'phishing', 'deface', 'spam_injection'];
        $category = in_array($decoded['category'] ?? '', $allowedCategories, true)
            ? (string) $decoded['category']
            : 'clean';
        $confidence = in_array($decoded['confidence'] ?? '', ['high', 'medium', 'low'], true)
            ? (string) $decoded['confidence']
            : 'low';
        $isSuspicious = (bool) ($decoded['is_suspicious'] ?? false) && $category !== 'clean';
        $reason = trim((string) ($decoded['reason'] ?? ''));
        $advice = trim((string) ($decoded['advice'] ?? ''));

        if ($reason === '') {
            $reason = $isSuspicious
                ? 'AI mendeteksi pola teks tidak wajar yang mengindikasikan peretasan/injeksi konten.'
                : 'Konten teks halaman tampak konsisten dan aman.';
        }

        $result = [
            'is_suspicious' => $isSuspicious,
            'category' => $category,
            'confidence' => $confidence,
            'reason' => $reason,
            'advice' => $advice,
            'snippet' => mb_substr($snippet, 0, 220),
            'cached' => false,
        ];

        Cache::put($cacheKey, $result, now()->addHours(6));

        return $result;
    }

    /**
     * Format a semantic defacement detection result into clean Markdown text for ErrorLog ai_summary.
     *
     * @param  array<string, mixed>  $scan
     */
    public function formatDefacementSummary(array $scan): string
    {
        $categoryMap = [
            'judi_slot' => 'Injeksi Judi / Slot Online',
            'phishing' => 'Konten Phishing / Scam',
            'deface' => 'Defacement Halaman Peretas',
            'spam_injection' => 'Injeksi Konten Spam / Ilegal',
        ];
        $label = $categoryMap[$scan['category'] ?? ''] ?? 'Anomali Konten Semantik';
        $confidence = strtoupper((string) ($scan['confidence'] ?? 'medium'));
        $reason = trim((string) ($scan['reason'] ?? 'Terdeteksi indikasi konten mencurigakan oleh AI.'));
        $advice = trim((string) ($scan['advice'] ?? ''));

        $lines = [
            '**Kemungkinan Penyebab:** ['.$label.' — Keyakinan '.$confidence.'] '.$reason,
        ];

        if ($advice !== '') {
            $lines[] = '';
            $lines[] = '**Langkah Perbaikan:**';
            $lines[] = '1. '.$advice;
            $lines[] = '2. Audit file `index.php`/template theme terbaru, ubah password admin/FTP, dan bersihkan script terinjeksi.';
        }

        return implode("\n", $lines);
    }

    /**
     * Analyze simultaneous unresolved incidents across websites and VPS servers to find shared root causes.
     *
     * @return array{
     *     success: bool,
     *     has_correlation: bool,
     *     cached: bool,
     *     active_count: int,
     *     title: ?string,
     *     root_cause: ?string,
     *     priority_steps: array<int, string>,
     *     affected_targets: array<int, string>,
     *     analyzed_at: ?string,
     *     message: string
     * }
     */
    public function correlateActiveIncidents(bool $forceRefresh = false): array
    {
        $activeLogs = ErrorLog::query()
            ->where('status', 'unresolved')
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $activeCount = $activeLogs->count();
        if ($activeCount < 2) {
            return [
                'success' => true,
                'has_correlation' => false,
                'cached' => false,
                'active_count' => $activeCount,
                'title' => null,
                'root_cause' => null,
                'priority_steps' => [],
                'affected_targets' => [],
                'analyzed_at' => null,
                'message' => $activeCount === 0
                    ? 'Semua target dalam kondisi normal. Tidak ada insiden aktif untuk dikorelasikan.'
                    : 'Hanya terdapat 1 insiden aktif. Korelasi lintas target otomatis aktif saat minimal 2 insiden terjadi bersamaan.',
            ];
        }

        $fingerprintSeed = $activeLogs
            ->map(fn (ErrorLog $log): string => implode(':', [
                $log->id,
                $log->category,
                $log->occurrence_count,
                $log->last_occurred_at?->timestamp ?? $log->occurred_at?->timestamp ?? 0,
            ]))
            ->implode('|');
        $cacheKey = 'ai:incident-correlation:'.sha1($fingerprintSeed);

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;

                return $cached;
            }
        }

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'has_correlation' => false,
                'cached' => false,
                'active_count' => $activeCount,
                'title' => null,
                'root_cause' => null,
                'priority_steps' => [],
                'affected_targets' => $activeLogs->pluck('target_name')->filter()->unique()->values()->all(),
                'analyzed_at' => null,
                'message' => 'AI API Key belum dikonfigurasi pada .env server.',
            ];
        }

        $incidentLines = $activeLogs->take(8)->map(function (ErrorLog $log): string {
            $timeWib = ($log->last_occurred_at ?? $log->occurred_at)?->copy()->timezone('Asia/Jakarta')->format('d/m H:i');
            $snippet = mb_substr(preg_replace('/\s+/', ' ', trim((string) ($log->technical_log ?? ''))) ?? '', 0, 90);

            return sprintf(
                '- [%s] %s | %s | HTTP %s | %s WIB (%dx) | %s',
                strtoupper((string) $log->target_type),
                $log->target_name,
                $log->category,
                $log->http_code ?: 'N/A',
                $timeWib ?: '-',
                (int) ($log->occurrence_count ?? 1),
                $snippet !== '' ? $snippet : '-'
            );
        })->implode("\n");

        $vpsWarningLines = VpsServer::query()
            ->whereIn('status', ['warning', 'penuh', 'offline'])
            ->limit(6)
            ->get()
            ->map(fn (VpsServer $vps): string => sprintf(
                '- VPS %s (%s): status=%s, CPU=%.1f%%, RAM=%.1f%%, Disk=%.1f%%',
                $vps->name,
                $vps->host ?: '-',
                $vps->status,
                (float) $vps->cpu_usage,
                (float) $vps->ram_usage,
                (float) $vps->disk_usage
            ))
            ->implode("\n");

        $prompt = implode("\n", array_filter([
            'Kamu adalah Principal SRE & Infrastructure Analyst PT Ardata Media.',
            'Terdapat beberapa insiden aktif bersamaan di dashboard monitoring. Korelasikan seluruh insiden lintas Website & VPS berikut untuk menemukan apakah ada AKAR MASALAH BERSAMA (shared host down, CPU/RAM VPS penuh menghantam beberapa web, DNS/SSL/Cloudflare putus serentak, database bottleneck, atau kampanye serangan massal).',
            '',
            'Daftar Insiden Aktif:',
            $incidentLines,
            $vpsWarningLines !== '' ? "\nKondisi Server VPS Bermasalah:\n".$vpsWarningLines : null,
            '',
            'Balas HANYA JSON valid (tanpa markdown) dengan skema persis:',
            '{"has_correlation":true,"title":"Judul singkat pola korelasi (maks 8 kata)","root_cause":"Penjelasan 2-3 kalimat Bahasa Indonesia tentang akar masalah bersama dan hubungan antar target","priority_steps":["Langkah prioritas 1","Langkah prioritas 2","Langkah prioritas 3"]}',
        ]));

        $decoded = $this->requestJsonFromDeepSeek($prompt, timeout: 20, maxTokens: 700);
        if (! is_array($decoded)) {
            $detail = $this->lastStructuredError ? ': '.$this->lastStructuredError : ' saat ini.';

            return [
                'success' => false,
                'has_correlation' => false,
                'cached' => false,
                'active_count' => $activeCount,
                'title' => null,
                'root_cause' => null,
                'priority_steps' => [],
                'affected_targets' => $activeLogs->pluck('target_name')->filter()->unique()->values()->all(),
                'analyzed_at' => null,
                'message' => 'Gagal mendapatkan analisa korelasi dari AI'.$detail,
            ];
        }

        $steps = collect($decoded['priority_steps'] ?? [])
            ->map(fn ($step): string => trim((string) $step))
            ->filter(fn (string $step): bool => $step !== '')
            ->take(4)
            ->values()
            ->all();

        $result = [
            'success' => true,
            'has_correlation' => (bool) ($decoded['has_correlation'] ?? true),
            'cached' => false,
            'active_count' => $activeCount,
            'title' => trim((string) ($decoded['title'] ?? 'Pola Gangguan Terkait Terdeteksi')),
            'root_cause' => trim((string) ($decoded['root_cause'] ?? 'Beberapa target mengalami gangguan pada jendela waktu berdekatan.')),
            'priority_steps' => $steps !== [] ? $steps : ['Periksa resource VPS & log web server utama sebelum menangani target satu per satu.'],
            'affected_targets' => $activeLogs->pluck('target_name')->filter()->unique()->values()->all(),
            'analyzed_at' => now()->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB',
            'message' => 'Korelasi insiden lintas target berhasil dianalisa AI.',
        ];

        Cache::put($cacheKey, $result, now()->addMinutes(30));

        return $result;
    }

    /**
     * Peek cached cross-target correlation without spending tokens if not yet analyzed.
     *
     * @return array{
     *     success: bool,
     *     has_correlation: bool,
     *     cached: bool,
     *     active_count: int,
     *     title: ?string,
     *     root_cause: ?string,
     *     priority_steps: array<int, string>,
     *     affected_targets: array<int, string>,
     *     analyzed_at: ?string,
     *     message: string
     * }
     */
    public function getCachedIncidentCorrelation(): array
    {
        $activeLogs = ErrorLog::query()
            ->where('status', 'unresolved')
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $activeCount = $activeLogs->count();
        if ($activeCount < 2) {
            return [
                'success' => true,
                'has_correlation' => false,
                'cached' => false,
                'active_count' => $activeCount,
                'title' => null,
                'root_cause' => null,
                'priority_steps' => [],
                'affected_targets' => [],
                'analyzed_at' => null,
                'message' => $activeCount === 0
                    ? 'Tidak ada insiden aktif. Korelasi AI akan siap saat minimal 2 target bermasalah bersamaan.'
                    : 'Baru ada 1 insiden aktif. Korelasi AI aktif otomatis saat minimal 2 insiden terjadi bersamaan.',
            ];
        }

        $fingerprintSeed = $activeLogs
            ->map(fn (ErrorLog $log): string => implode(':', [
                $log->id,
                $log->category,
                $log->occurrence_count,
                $log->last_occurred_at?->timestamp ?? $log->occurred_at?->timestamp ?? 0,
            ]))
            ->implode('|');
        $cacheKey = 'ai:incident-correlation:'.sha1($fingerprintSeed);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $cached['cached'] = true;

            return $cached;
        }

        return [
            'success' => true,
            'has_correlation' => false,
            'cached' => false,
            'active_count' => $activeCount,
            'title' => null,
            'root_cause' => null,
            'priority_steps' => [],
            'affected_targets' => $activeLogs->pluck('target_name')->filter()->unique()->values()->all(),
            'analyzed_at' => null,
            'message' => sprintf('Terdeteksi %d insiden aktif bersamaan. Klik "Analisa Korelasi AI" untuk mencari akar masalah bersama.', $activeCount),
        ];
    }

    /**
     * Extract compact visible plain text from an HTML response body for semantic AI inspection.
     */
    protected function extractVisibleText(string $html): string
    {
        $title = '';
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $titleMatch) === 1) {
            $title = trim(html_entity_decode(strip_tags($titleMatch[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $cleaned = preg_replace('/<(script|style|noscript|svg|template)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
        $cleaned = preg_replace('/<!--.*?-->/s', ' ', $cleaned) ?? $cleaned;
        $plain = html_entity_decode(strip_tags($cleaned), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim((string) preg_replace('/\s+/', ' ', $plain));

        if ($title !== '' && ! str_starts_with(mb_strtolower($plain), mb_strtolower($title))) {
            $plain = trim($title.' — '.$plain);
        }

        return $plain;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function requestJsonFromDeepSeek(string $prompt, int $timeout = 8, int $maxTokens = 180): ?array
    {
        $this->lastStructuredError = null;
        $apiKey = trim((string) config('services.ai.api_key', ''));
        if ($apiKey === '') {
            $this->lastStructuredError = 'AI_API_KEY belum dikonfigurasi.';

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
                $this->lastStructuredError = 'AI mengembalikan respons kosong.';

                return null;
            }

            $cleaned = trim($raw);
            if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $cleaned, $m) === 1) {
                $cleaned = $m[1];
            } elseif (preg_match('/(\{.*\})/s', $cleaned, $m) === 1) {
                $cleaned = $m[1];
            }

            $decoded = json_decode($cleaned, true);
            if (! is_array($decoded)) {
                $this->lastStructuredError = 'Format JSON respons AI tidak valid/terpotong.';

                return null;
            }

            return $decoded;
        } catch (Throwable $e) {
            $this->lastStructuredError = $e->getMessage();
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
