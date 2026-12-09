<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\MonitoringLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiDiagnosisService
{
    private const DEFAULT_GEMINI_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    private const DEFAULT_OPENAI_URL = 'https://api.openai.com/v1/chat/completions';

    /**
     * Analyze an incident using the configured AI provider and cache the result on the ErrorLog record.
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

        $provider = strtolower(trim((string) config('services.ai.provider', 'gemini')));
        $model = trim((string) config('services.ai.model', 'gemini-3.5-flash-lite'));
        $timeout = max(5, (int) config('services.ai.timeout', 15));
        $prompt = $this->buildPrompt($log);

        try {
            $summary = $provider === 'gemini'
                ? $this->requestGemini($apiKey, $model, $prompt, $timeout)
                : $this->requestOpenAiCompatible($apiKey, $model, $prompt, $timeout);

            if ($summary === null || trim($summary) === '') {
                return [
                    'success' => false,
                    'cached' => false,
                    'summary' => null,
                    'message' => 'Provider AI tidak mengembalikan teks diagnosa.',
                ];
            }

            $cleanSummary = $this->normalizeSummary($summary);
            $log->update([
                'ai_summary' => $cleanSummary,
                'ai_analyzed_at' => now(),
            ]);

            return [
                'success' => true,
                'cached' => false,
                'summary' => $cleanSummary,
                'message' => 'Analisa AI berhasil dibuat dan disimpan.',
            ];
        } catch (Throwable $e) {
            Log::warning('AI diagnosis failed for error log #'.$log->id.': '.$e->getMessage());

            return [
                'success' => false,
                'cached' => false,
                'summary' => null,
                'message' => 'Gagal menghubungi API AI: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Use the configured AI provider to auto-detect a website's tech stack from HTTP headers and HTML snippet.
     *
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function detectTechStackWithAi(string $url, array $headers, string $htmlBody): ?string
    {
        if (! config('services.ai.enabled', true)) {
            return null;
        }

        $apiKey = trim((string) config('services.ai.api_key', ''));
        if ($apiKey === '') {
            return null;
        }

        $provider = strtolower(trim((string) config('services.ai.provider', 'gemini')));
        $model = trim((string) config('services.ai.model', 'gemini-3.5-flash-lite'));
        $timeout = min(8, max(4, (int) config('services.ai.timeout', 8)));

        $interestingHeaders = [];
        foreach ($headers as $key => $val) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, ['server', 'x-powered-by', 'x-generator', 'x-vercel-id', 'x-nextjs-cache', 'x-drupal-cache', 'cf-ray', 'via', 'set-cookie'], true)) {
                $strVal = is_array($val) ? implode('; ', $val) : (string) $val;
                if ($lowerKey === 'set-cookie') {
                    // Only send cookie names, never values
                    preg_match_all('/(?:^|;\s*)([a-zA-Z0-9_\-]+)=/', $strVal, $m);
                    $strVal = implode(', ', array_unique($m[1] ?? []));
                }
                if ($strVal !== '') {
                    $interestingHeaders[] = $key.': '.mb_substr($strVal, 0, 180);
                }
            }
        }

        $headSnippet = '';
        if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $htmlBody, $headMatch) === 1) {
            $headSnippet = $headMatch[1];
        } else {
            $headSnippet = $htmlBody;
        }
        $headSnippet = trim(preg_replace('/\s+/', ' ', $headSnippet) ?? '');
        $headSnippet = mb_substr($headSnippet, 0, 2200);

        $prompt = implode("\n", [
            'Identifikasi tech stack utama dari website berikut berdasarkan URL, HTTP headers, dan potongan HTML.',
            'Balas HANYA dengan nama tech stack singkat (maksimal 3-4 kata, tanpa penjelasan, tanpa tanda kutip, tanpa titik).',
            'Contoh jawaban yang valid: WordPress, Laravel, Laravel + React, Next.js, Vue.js, CodeIgniter, Node.js, Custom PHP, Static HTML.',
            'Jika benar-benar tidak dapat ditentukan, balas persis: UNKNOWN',
            '',
            'URL: '.$url,
            'Headers: '.($interestingHeaders !== [] ? implode(' | ', $interestingHeaders) : '-'),
            'HTML Snippet: '.($headSnippet !== '' ? $headSnippet : '-'),
        ]);

        try {
            $raw = $provider === 'gemini'
                ? $this->requestGemini($apiKey, $model, $prompt, $timeout)
                : $this->requestOpenAiCompatible($apiKey, $model, $prompt, $timeout);

            if (! is_string($raw)) {
                return null;
            }

            $clean = trim(str_replace(["\r", "\n", '"', "'", '`', '*'], ' ', $raw));
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '', " .:-");

            if ($clean === '' || strtoupper($clean) === 'UNKNOWN' || mb_strlen($clean) > 60) {
                return null;
            }

            return $clean;
        } catch (Throwable $e) {
            Log::debug('AI tech stack detection failed for '.$url.': '.$e->getMessage());

            return null;
        }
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
     * Build a structured Indonesian diagnostic prompt from ErrorLog and recent MonitoringLog entries.
     */
    public function buildPrompt(ErrorLog $log): string
    {
        $recentLogs = $this->fetchRecentTelemetry($log);

        $contextLines = [
            'Target: '.($log->target_name ?: '-').' ('.strtoupper((string) $log->target_type).')',
            'Kategori Insiden: '.($log->category ?: '-'),
            'Kode HTTP / Status: '.($log->http_code ?: 'N/A'),
            'Response Time: '.($log->response_time_ms !== null ? $log->response_time_ms.' ms' : 'N/A'),
            'URL Awal: '.($log->initial_url ?: '-'),
            'URL Redirect: '.($log->redirect_url ?: '-'),
            'Frekuensi Kejadian: '.($log->occurrence_count ?? 1).'x',
            'Log Teknis:',
            trim((string) ($log->technical_log ?: 'Tidak ada log teknis tambahan.')),
        ];

        if ($recentLogs !== []) {
            $contextLines[] = '';
            $contextLines[] = 'Riwayat Pengecekan Terakhir (monitoring_logs):';
            foreach ($recentLogs as $entry) {
                $contextLines[] = '- '.$entry;
            }
        }

        return implode("\n", [
            'Kamu adalah AI Incident Analyst untuk tim IT PT Ardata Media.',
            'Analisa data insiden monitoring berikut dan berikan diagnosa ringkas dalam Bahasa Indonesia yang mudah dipahami oleh tim IT operasional.',
            '',
            'Format jawaban WAJIB persis seperti ini (plain text tanpa markdown bold/heading):',
            'Penyebab Kemungkinan:',
            '<1-2 kalimat penjelasan penyebab paling mungkin berdasarkan log>',
            '',
            'Langkah Perbaikan Cepat:',
            '1. <langkah praktis pertama>',
            '2. <langkah praktis kedua>',
            '3. <langkah praktis ketiga jika perlu>',
            '',
            'Data Insiden:',
            implode("\n", $contextLines),
        ]);
    }

    /**
     * Fetch up to 5 recent monitoring telemetry entries for the affected target.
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
            ->limit(5)
            ->get()
            ->map(function (MonitoringLog $item): string {
                $time = $item->checked_at?->copy()->timezone('Asia/Jakarta')->format('d/m H:i') ?? '-';
                $health = $item->is_healthy ? 'NORMAL' : 'BERMASALAH';

                return sprintf('[%s WIB | %s] %s', $time, $health, $item->summary ?: $item->status);
            })
            ->all();
    }

    protected function requestGemini(string $apiKey, string $model, string $prompt, int $timeout): ?string
    {
        $configuredBase = trim((string) config('services.ai.base_url', ''));
        $baseUrl = $configuredBase !== '' ? rtrim($configuredBase, '/') : self::DEFAULT_GEMINI_BASE_URL;
        $endpoint = sprintf('%s/models/%s:generateContent', $baseUrl, $model !== '' ? $model : 'gemini-3.5-flash-lite');

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
            ])
            ->post($endpoint, [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 500,
                ],
            ]);

        if (! $response->successful()) {
            $apiMessage = $response->json('error.message');
            throw new \RuntimeException($apiMessage ?: 'Gemini API HTTP '.$response->status());
        }

        $parts = $response->json('candidates.0.content.parts');
        if (! is_array($parts)) {
            return null;
        }

        $texts = [];
        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $texts[] = $part['text'];
            }
        }

        return $texts !== [] ? implode("\n", $texts) : null;
    }

    protected function requestOpenAiCompatible(string $apiKey, string $model, string $prompt, int $timeout): ?string
    {
        $configuredBase = trim((string) config('services.ai.base_url', ''));
        $endpoint = $configuredBase !== '' ? $configuredBase : self::DEFAULT_OPENAI_URL;

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->withToken($apiKey)
            ->post($endpoint, [
                'model' => $model !== '' ? $model : 'gpt-4o-mini',
                'temperature' => 0.2,
                'max_tokens' => 500,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'Kamu adalah AI Incident Analyst untuk tim IT PT Ardata Media. Jawab ringkas dalam Bahasa Indonesia.',
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt,
                    ],
                ],
            ]);

        if (! $response->successful()) {
            $apiMessage = $response->json('error.message');
            throw new \RuntimeException($apiMessage ?: 'OpenAI-compatible API HTTP '.$response->status());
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
