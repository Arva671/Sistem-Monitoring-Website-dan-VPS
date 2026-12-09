<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class SerperSearchService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.serper.key')) || ! empty(config('services.serpapi.key'));
    }

    public function activeProvider(): ?string
    {
        if (! empty(config('services.serper.key'))) {
            return 'serper';
        }

        if (! empty(config('services.serpapi.key'))) {
            return 'serpapi';
        }

        return null;
    }

    /**
     * Check indicative Google SERP presence using official Serper.dev (or SerpApi fallback)
     * with exact URL normalization so sub-pages do not trigger false positives.
     *
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     found: bool,
     *     is_indicative: bool,
     *     query: string,
     *     matched_url: string|null,
     *     matched_title: string|null,
     *     position: int|null,
     *     result_count: int,
     *     error: string|null
     * }
     */
    public function checkSiteIndex(string $targetUrl): array
    {
        $serperKey = (string) config('services.serper.key', '');
        $serpApiKey = (string) config('services.serpapi.key', '');

        $cleanQueryUrl = $this->cleanQueryUrl($targetUrl);
        $query = 'site:'.$cleanQueryUrl;

        if ($serperKey !== '') {
            return $this->querySerper($serperKey, $targetUrl, $query);
        }

        if ($serpApiKey !== '') {
            return $this->querySerpApi($serpApiKey, $targetUrl, $query);
        }

        return [
            'ok' => false,
            'provider' => 'none',
            'found' => false,
            'is_indicative' => true,
            'query' => $query,
            'matched_url' => null,
            'matched_title' => null,
            'position' => null,
            'result_count' => 0,
            'error' => 'SERPER_API_KEY atau SERPAPI_KEY belum diisi di .env.',
        ];
    }

    /**
     * Verify whether two URLs represent the same page (normalizing protocol, www prefix,
     * and trailing slash on non-root paths while preserving query strings).
     */
    public function urlsMatchForSerp(string $targetUrl, string $candidateUrl): bool
    {
        return $this->normalizeForSerpMatch($targetUrl) === $this->normalizeForSerpMatch($candidateUrl);
    }

    public function normalizeForSerpMatch(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }

        $host = strtolower((string) $parts['host']);
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $host.$path.$query;
    }

    /**
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     found: bool,
     *     is_indicative: bool,
     *     query: string,
     *     matched_url: string|null,
     *     matched_title: string|null,
     *     position: int|null,
     *     result_count: int,
     *     error: string|null
     * }
     */
    protected function querySerper(string $apiKey, string $targetUrl, string $query): array
    {
        $endpoint = (string) config('services.serper.endpoint', 'https://google.serper.dev/search');

        try {
            $response = Http::timeout(12)
                ->withHeaders([
                    'X-API-KEY' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, [
                    'q' => $query,
                    'gl' => 'id',
                    'hl' => 'id',
                    'num' => 10,
                ]);

            $payload = $response->json();
            if (! $response->successful() || ! is_array($payload)) {
                $err = is_array($payload) && isset($payload['message'])
                    ? (string) $payload['message']
                    : 'Serper API mengembalikan HTTP '.$response->status();

                return $this->errorResponse('serper', $query, $err);
            }

            $organic = is_array($payload['organic'] ?? null) ? $payload['organic'] : [];

            return $this->evaluateOrganicMatches('serper', $targetUrl, $query, $organic);
        } catch (Throwable $e) {
            return $this->errorResponse('serper', $query, 'Gagal menghubungi Serper API: '.$e->getMessage());
        }
    }

    /**
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     found: bool,
     *     is_indicative: bool,
     *     query: string,
     *     matched_url: string|null,
     *     matched_title: string|null,
     *     position: int|null,
     *     result_count: int,
     *     error: string|null
     * }
     */
    protected function querySerpApi(string $apiKey, string $targetUrl, string $query): array
    {
        $endpoint = (string) config('services.serpapi.endpoint', 'https://serpapi.com/search.json');

        try {
            $response = Http::timeout(15)->get($endpoint, [
                'engine' => 'google',
                'q' => $query,
                'gl' => 'id',
                'hl' => 'id',
                'num' => 10,
                'api_key' => $apiKey,
            ]);

            $payload = $response->json();
            if (! $response->successful() || ! is_array($payload)) {
                $err = is_array($payload) && isset($payload['error'])
                    ? (string) $payload['error']
                    : 'SerpApi mengembalikan HTTP '.$response->status();

                return $this->errorResponse('serpapi', $query, $err);
            }

            $organic = is_array($payload['organic_results'] ?? null) ? $payload['organic_results'] : [];

            return $this->evaluateOrganicMatches('serpapi', $targetUrl, $query, $organic);
        } catch (Throwable $e) {
            return $this->errorResponse('serpapi', $query, 'Gagal menghubungi SerpApi: '.$e->getMessage());
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $organic
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     found: bool,
     *     is_indicative: bool,
     *     query: string,
     *     matched_url: string|null,
     *     matched_title: string|null,
     *     position: int|null,
     *     result_count: int,
     *     error: string|null
     * }
     */
    protected function evaluateOrganicMatches(string $provider, string $targetUrl, string $query, array $organic): array
    {
        foreach ($organic as $idx => $item) {
            $link = (string) ($item['link'] ?? '');
            if ($link !== '' && $this->urlsMatchForSerp($targetUrl, $link)) {
                return [
                    'ok' => true,
                    'provider' => $provider,
                    'found' => true,
                    'is_indicative' => true,
                    'query' => $query,
                    'matched_url' => $link,
                    'matched_title' => isset($item['title']) ? (string) $item['title'] : null,
                    'position' => isset($item['position']) ? (int) $item['position'] : ($idx + 1),
                    'result_count' => count($organic),
                    'error' => null,
                ];
            }
        }

        return [
            'ok' => true,
            'provider' => $provider,
            'found' => false,
            'is_indicative' => true,
            'query' => $query,
            'matched_url' => null,
            'matched_title' => null,
            'position' => null,
            'result_count' => count($organic),
            'error' => null,
        ];
    }

    protected function cleanQueryUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return trim($url);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '';
        if ($path !== '' && $path !== '/') {
            $path = rtrim($path, '/');
        } elseif ($path === '/') {
            $path = '';
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$path.$query;
    }

    /**
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     found: bool,
     *     is_indicative: bool,
     *     query: string,
     *     matched_url: null,
     *     matched_title: null,
     *     position: null,
     *     result_count: int,
     *     error: string
     * }
     */
    protected function errorResponse(string $provider, string $query, string $error): array
    {
        return [
            'ok' => false,
            'provider' => $provider,
            'found' => false,
            'is_indicative' => true,
            'query' => $query,
            'matched_url' => null,
            'matched_title' => null,
            'position' => null,
            'result_count' => 0,
            'error' => $error,
        ];
    }
}
