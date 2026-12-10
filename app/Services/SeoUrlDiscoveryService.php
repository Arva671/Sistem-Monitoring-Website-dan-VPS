<?php

namespace App\Services;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use Illuminate\Support\Facades\Http;
use Throwable;

class SeoUrlDiscoveryService
{
    private const EXCLUDED_SUB_SITEMAP_KEYWORDS = [
        'attachment',
        'image',
        'author',
        'tag',
        'post_tag',
        'category',
        'user-sitemap',
        'video',
    ];

    private const EXCLUDED_ASSET_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'avif', 'bmp', 'tiff',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt',
        'zip', 'rar', '7z', 'tar', 'gz', 'bz2',
        'mp4', 'mp3', 'wav', 'ogg', 'webm', 'avi', 'mov',
        'css', 'js', 'mjs', 'map', 'json', 'xml', 'rss', 'atom',
        'woff', 'woff2', 'ttf', 'eot', 'otf',
    ];

    private const EXCLUDED_PATH_REGEX = '#^/(?:wp-content(?:/|$)|wp-admin(?:/|$)|wp-login\.php$|wp-includes(?:/|$)|wp-json(?:/|$)|feed(?:/|$)|comments/feed(?:/|$)|author(?:/|$)|tag(?:/|$)|category(?:/|$)|attachment(?:/|$)|trackback(?:/|$)|cdn-cgi(?:/|$)|cgi-bin(?:/|$))|/(?:feed|trackback|embed)/?$#i';

    public function __construct(
        protected SitemapWatcherService $sitemapWatcherService,
        protected SeoTechnicalAuditService $technicalAuditService
    ) {}

    /**
     * Discover Post & Page URLs for a website using 3-layer fallback (stops at first layer with results):
     * Layer 1: Smart Sitemap (robots.txt Sitemap: + standard XML sitemap paths, skipping non-content sub-sitemaps)
     * Layer 2: WordPress REST API fallback (/wp-json/wp/v2/posts & /wp-json/wp/v2/pages)
     * Layer 3: Lightweight internal link crawler (same-domain <a href>, depth 1-2, Vercel-safe limits)
     *
     * @return array{
     *     ok: bool,
     *     layer: ?string,
     *     layer_label: string,
     *     discovered: int,
     *     imported: int,
     *     updated: int,
     *     total_urls: int,
     *     message: string
     * }
     */
    public function discoverForWebsite(Website $website, int $maxUrls = 2000): array
    {
        $maxUrls = max(10, min(5000, $maxUrls));
        $targetUrl = trim((string) $website->url);
        $origin = $this->extractOrigin($targetUrl);
        $baseHost = $this->normalizeHost($targetUrl);

        if ($origin === '' || $baseHost === '') {
            return [
                'ok' => false,
                'layer' => null,
                'layer_label' => 'Tidak Diketahui',
                'discovered' => 0,
                'imported' => 0,
                'updated' => 0,
                'total_urls' => 0,
                'message' => 'URL website tidak valid untuk discovery.',
            ];
        }

        $property = $this->ensurePropertyAndHomepage($website);

        // Layer 1: Smart Sitemap
        $layer = 'sitemap';
        $layerLabel = 'Lapis 1 (Smart Sitemap)';
        $candidates = $this->trySmartSitemapDiscovery($property, $origin, $baseHost, $maxUrls);

        // Layer 2: WordPress REST API fallback
        if ($candidates === []) {
            $layer = 'wp_api';
            $layerLabel = 'Lapis 2 (WordPress REST API)';
            $candidates = $this->tryWordPressApiDiscovery($origin, $baseHost, $maxUrls);
        }

        // Layer 3: Lightweight Internal Link Crawler
        if ($candidates === []) {
            $layer = 'crawler';
            $layerLabel = 'Lapis 3 (Internal Link Crawler)';
            $candidates = $this->tryLightweightCrawlerDiscovery($targetUrl, $baseHost, $maxUrls);
        }

        $homepageUrl = SeoUrl::normalizeStoredUrl($targetUrl);
        if (! isset($candidates[$homepageUrl]) && $this->isValidContentUrl($homepageUrl, $baseHost)) {
            $candidates[$homepageUrl] = [
                'url' => $homepageUrl,
                'lastmod' => null,
                'priority' => null,
                'in_sitemap' => $layer === 'sitemap',
            ];
        }

        if (count($candidates) === 0) {
            return [
                'ok' => false,
                'layer' => null,
                'layer_label' => 'Tidak Ada Hasil',
                'discovered' => 0,
                'imported' => 0,
                'updated' => 0,
                'total_urls' => $property->urls()->count(),
                'message' => 'Tidak ditemukan URL Post/Page yang dapat diakses dari sitemap, WP REST API, maupun crawl halaman utama.',
            ];
        }

        $imported = 0;
        $updated = 0;
        $source = $layer;
        $now = now();

        $existingByHash = SeoUrl::query()
            ->where('seo_property_id', $property->id)
            ->get()
            ->keyBy('url_hash');

        $toInsert = [];

        foreach (array_slice(array_values($candidates), 0, $maxUrls) as $item) {
            $normalizedUrl = SeoUrl::normalizeStoredUrl($item['url']);
            $urlHash = SeoUrl::makeUrlHash($normalizedUrl);

            /** @var SeoUrl|null $existing */
            $existing = $existingByHash->get($urlHash);

            if ($existing) {
                $patch = [];
                if (! empty($item['in_sitemap']) && ! $existing->in_sitemap) {
                    $patch['in_sitemap'] = true;
                    $patch['is_removed_from_sitemap'] = false;
                }
                if (! empty($item['lastmod']) && $existing->sitemap_lastmod !== $item['lastmod']) {
                    $patch['sitemap_lastmod'] = $item['lastmod'];
                }
                if (! empty($item['priority']) && $existing->sitemap_priority !== $item['priority']) {
                    $patch['sitemap_priority'] = $item['priority'];
                }
                if ($patch !== []) {
                    $existing->update($patch);
                    $updated++;
                }

                continue;
            }

            if (isset($toInsert[$urlHash])) {
                continue;
            }

            $toInsert[$urlHash] = [
                'seo_property_id' => $property->id,
                'url' => $normalizedUrl,
                'url_hash' => $urlHash,
                'source' => $source,
                'index_status' => 'pending',
                'is_indexable' => true,
                'in_sitemap' => (bool) ($item['in_sitemap'] ?? false),
                'is_removed_from_sitemap' => false,
                'sitemap_lastmod' => $item['lastmod'] ?? null,
                'sitemap_priority' => $item['priority'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $imported++;
        }

        if ($toInsert !== []) {
            foreach (array_chunk(array_values($toInsert), 200) as $chunk) {
                SeoUrl::query()->insert($chunk);
            }
        }

        $propertyPatch = ['last_synced_at' => now()];
        if ($layer === 'sitemap' && ! empty($this->discoveredSitemapUrl) && empty($property->sitemap_url)) {
            $propertyPatch['sitemap_url'] = $this->discoveredSitemapUrl;
        }
        $property->update($propertyPatch);

        $totalUrls = $property->urls()->count();

        return [
            'ok' => true,
            'layer' => $layer,
            'layer_label' => $layerLabel,
            'discovered' => count($candidates),
            'imported' => $imported,
            'updated' => $updated,
            'total_urls' => $totalUrls,
            'message' => sprintf(
                'Auto-Discovery via %s selesai: %d URL Post/Page ditemukan (%d baru ditambahkan, total %d URL tersimpan).',
                $layerLabel,
                count($candidates),
                $imported,
                $totalUrls
            ),
        ];
    }

    protected ?string $discoveredSitemapUrl = null;

    /**
     * Layer 1: Discover Post/Page URLs from robots.txt Sitemap directives & standard XML sitemaps,
     * skipping non-content sub-sitemaps (attachment, image, author, tag, category).
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    protected function trySmartSitemapDiscovery(SeoProperty $property, string $origin, string $baseHost, int $maxUrls): array
    {
        $this->discoveredSitemapUrl = null;
        $candidateSitemaps = [];

        if (! empty($property->sitemap_url)) {
            $candidateSitemaps[] = trim((string) $property->sitemap_url);
        }

        foreach ($this->fetchRobotsSitemapDirectives($origin) as $robotsSitemap) {
            $candidateSitemaps[] = $robotsSitemap;
        }

        $candidateSitemaps[] = $origin.'/sitemap_index.xml';
        $candidateSitemaps[] = $origin.'/wp-sitemap.xml';
        $candidateSitemaps[] = $origin.'/sitemap.xml';

        $candidateSitemaps = array_values(array_unique(array_filter($candidateSitemaps)));

        foreach ($candidateSitemaps as $rootSitemap) {
            if ($this->isExcludedSubSitemap($rootSitemap)) {
                continue;
            }

            $visited = [];
            $collected = [];
            $this->collectSmartSitemapUrls($rootSitemap, 0, 2, $maxUrls, $baseHost, $visited, $collected);

            if ($collected !== []) {
                $this->discoveredSitemapUrl = $rootSitemap;

                return $collected;
            }
        }

        return [];
    }

    /**
     * Layer 2: WordPress REST API fallback (/wp-json/wp/v2/posts & /pages).
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    protected function tryWordPressApiDiscovery(string $origin, string $baseHost, int $maxUrls): array
    {
        $collected = [];
        $endpoints = [
            $origin.'/wp-json/wp/v2/posts?per_page=50&_fields=link,modified',
            $origin.'/wp-json/wp/v2/pages?per_page=50&_fields=link,modified',
        ];

        foreach ($endpoints as $endpoint) {
            if (count($collected) >= $maxUrls) {
                break;
            }

            try {
                $response = Http::timeout(5)
                    ->connectTimeout(3)
                    ->withoutVerifying()
                    ->acceptJson()
                    ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0 (+WP Discovery)'])
                    ->get($endpoint);

                if (! $response->successful()) {
                    continue;
                }

                $items = $response->json();
                if (! is_array($items)) {
                    continue;
                }

                foreach ($items as $item) {
                    if (! is_array($item) || empty($item['link'])) {
                        continue;
                    }

                    $normalized = $this->sanitizeAndNormalizeUrl((string) $item['link'], $origin);
                    if ($normalized === null || ! $this->isValidContentUrl($normalized, $baseHost)) {
                        continue;
                    }

                    $collected[$normalized] = [
                        'url' => $normalized,
                        'lastmod' => ! empty($item['modified']) ? mb_substr((string) $item['modified'], 0, 60) : null,
                        'priority' => null,
                        'in_sitemap' => false,
                    ];

                    if (count($collected) >= $maxUrls) {
                        break;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $collected;
    }

    /**
     * Layer 3: Lightweight same-domain internal link crawler (depth 1-2, hard timeout/request cap for Vercel).
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    protected function tryLightweightCrawlerDiscovery(string $startUrl, string $baseHost, int $maxUrls): array
    {
        $queue = [['url' => SeoUrl::normalizeStoredUrl($startUrl), 'depth' => 0]];
        $fetched = [];
        $discovered = [];
        $maxFetchPages = 10;
        $maxDepth = 1;
        $deadline = microtime(true) + 8.0;

        while ($queue !== [] && count($fetched) < $maxFetchPages && count($discovered) < $maxUrls) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $current = array_shift($queue);
            $pageUrl = $current['url'];
            $depth = $current['depth'];

            if (isset($fetched[$pageUrl])) {
                continue;
            }
            $fetched[$pageUrl] = true;

            try {
                $response = Http::timeout(4)
                    ->connectTimeout(3)
                    ->withoutVerifying()
                    ->withHeaders([
                        'User-Agent' => 'ArdataSeoMonitor/1.0 (+Internal Link Discovery)',
                        'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                    ])
                    ->get($pageUrl);

                $status = $response->status();
                if ($status >= 200 && $status < 400 && $this->isValidContentUrl($pageUrl, $baseHost)) {
                    $discovered[$pageUrl] = [
                        'url' => $pageUrl,
                        'lastmod' => null,
                        'priority' => null,
                        'in_sitemap' => false,
                    ];
                }

                $contentType = strtolower((string) $response->header('Content-Type'));
                if ($status !== 200 || ($contentType !== '' && ! str_contains($contentType, 'text/html') && ! str_contains($contentType, 'application/xhtml'))) {
                    continue;
                }

                $html = (string) $response->body();
                if ($html === '' || preg_match_all('/<a\b[^>]*\bhref\s*=\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s>]+))/i', $html, $matches) === false) {
                    continue;
                }

                $rawHrefs = array_filter(array_map(
                    static fn (string $a, string $b, string $c): string => $a !== '' ? $a : ($b !== '' ? $b : $c),
                    $matches[1],
                    $matches[2],
                    $matches[3]
                ));

                foreach ($rawHrefs as $href) {
                    if (count($discovered) >= $maxUrls) {
                        break;
                    }

                    $normalized = $this->sanitizeAndNormalizeUrl(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $pageUrl);
                    if ($normalized === null || ! $this->isValidContentUrl($normalized, $baseHost)) {
                        continue;
                    }

                    if (! isset($discovered[$normalized])) {
                        $discovered[$normalized] = [
                            'url' => $normalized,
                            'lastmod' => null,
                            'priority' => null,
                            'in_sitemap' => false,
                        ];
                    }

                    if ($depth < $maxDepth && ! isset($fetched[$normalized]) && count($queue) < 25) {
                        $queue[] = ['url' => $normalized, 'depth' => $depth + 1];
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $discovered;
    }

    /**
     * @param  array<string, bool>  $visited
     * @param  array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>  $collected
     */
    protected function collectSmartSitemapUrls(
        string $sitemapUrl,
        int $depth,
        int $maxDepth,
        int $maxUrls,
        string $baseHost,
        array &$visited,
        array &$collected
    ): void {
        if ($depth > $maxDepth || count($collected) >= $maxUrls || count($visited) >= 15) {
            return;
        }
        if ($sitemapUrl === '' || isset($visited[$sitemapUrl]) || $this->isExcludedSubSitemap($sitemapUrl)) {
            return;
        }
        $visited[$sitemapUrl] = true;

        try {
            $response = Http::timeout(8)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0 (+Smart Sitemap Discovery)'])
                ->get($sitemapUrl);

            if (! $response->successful()) {
                return;
            }

            $parsed = $this->sitemapWatcherService->parseSitemapXmlDetailed((string) $response->body());
            if ($parsed['type'] === 'index') {
                foreach ($parsed['sitemaps'] as $childSitemap) {
                    if (count($collected) >= $maxUrls || count($visited) >= 15) {
                        break;
                    }
                    $this->collectSmartSitemapUrls($childSitemap, $depth + 1, $maxDepth, $maxUrls, $baseHost, $visited, $collected);
                }

                return;
            }

            foreach ($parsed['entries'] as $entry) {
                $normalized = $this->sanitizeAndNormalizeUrl($entry['loc'], $sitemapUrl);
                if ($normalized === null || ! $this->isValidContentUrl($normalized, $baseHost)) {
                    continue;
                }

                $collected[$normalized] = [
                    'url' => $normalized,
                    'lastmod' => $entry['lastmod'],
                    'priority' => $entry['priority'],
                    'in_sitemap' => true,
                ];

                if (count($collected) >= $maxUrls) {
                    break;
                }
            }
        } catch (Throwable) {
            return;
        }
    }

    /**
     * @return array<int, string>
     */
    protected function fetchRobotsSitemapDirectives(string $origin): array
    {
        try {
            $response = Http::timeout(6)
                ->connectTimeout(4)
                ->withoutVerifying()
                ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0'])
                ->get($origin.'/robots.txt');

            if (! $response->successful()) {
                return [];
            }

            $body = (string) $response->body();
            if (preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $body, $matches) !== false) {
                return array_values(array_unique(array_filter(
                    array_map('trim', $matches[1]),
                    static fn (string $u): bool => preg_match('#^https?://#i', $u) === 1
                )));
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    public function isExcludedSubSitemap(string $sitemapUrl): bool
    {
        $path = strtolower((string) (parse_url($sitemapUrl, PHP_URL_PATH) ?: $sitemapUrl));
        foreach (self::EXCLUDED_SUB_SITEMAP_KEYWORDS as $keyword) {
            if (str_contains($path, $keyword)) {
                return true;
            }
        }

        return false;
    }

    public function sanitizeAndNormalizeUrl(string $rawHref, string $baseUrl): ?string
    {
        $trimmed = trim($rawHref);
        if ($trimmed === ''
            || str_starts_with($trimmed, '#')
            || preg_match('/^(mailto:|tel:|javascript:|data:|blob:)/i', $trimmed) === 1) {
            return null;
        }

        $withoutFragment = preg_replace('/#.*$/', '', $trimmed) ?? $trimmed;
        if ($withoutFragment === '') {
            return null;
        }

        $resolved = preg_match('#^https?://#i', $withoutFragment) === 1
            ? $withoutFragment
            : $this->technicalAuditService->resolveRelativeUrl($baseUrl, $withoutFragment);

        if (preg_match('#^https?://#i', $resolved) !== 1) {
            return null;
        }

        return SeoUrl::normalizeStoredUrl($resolved);
    }

    public function isValidContentUrl(string $url, string $baseHost): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = $this->normalizeHost($url);
        if ($host === '' || $host !== $baseHost) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }

        if (preg_match(self::EXCLUDED_PATH_REGEX, $path) === 1) {
            return false;
        }

        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::EXCLUDED_ASSET_EXTENSIONS, true)) {
            return false;
        }

        $query = (string) ($parts['query'] ?? '');
        if ($query !== '') {
            parse_str($query, $queryParams);
            foreach (['replytocom', 'attachment_id', 'preview', 'share', 'print', 'feed'] as $blockedParam) {
                if (array_key_exists($blockedParam, $queryParams)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function ensurePropertyAndHomepage(Website $website): SeoProperty
    {
        $property = SeoProperty::query()->firstOrCreate(
            ['website_id' => $website->id],
            [
                'name' => $website->name,
                'base_url' => rtrim($website->url, '/'),
                'preferred_method' => 'auto',
                'is_active' => true,
                'check_interval_minutes' => max(60, (int) $website->check_interval_minutes),
            ]
        );

        $normalizedHome = SeoUrl::normalizeStoredUrl($website->url);
        SeoUrl::query()->firstOrCreate(
            [
                'seo_property_id' => $property->id,
                'url_hash' => SeoUrl::makeUrlHash($normalizedHome),
            ],
            [
                'url' => $normalizedHome,
                'source' => 'manual',
                'index_status' => 'pending',
                'is_indexable' => true,
                'in_sitemap' => false,
            ]
        );

        return $property;
    }

    protected function extractOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $portSuffix = ($port !== null && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)))
            ? ':'.$port
            : '';

        return $scheme.'://'.$host.$portSuffix;
    }

    protected function normalizeHost(string $url): string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }
}
