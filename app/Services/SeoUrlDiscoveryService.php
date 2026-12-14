<?php

namespace App\Services;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Support\MonitorHttp;
use Throwable;

class SeoUrlDiscoveryService
{
    /**
     * Boundary-aware sub-sitemap exclusion pattern: matches page/product/taxonomy/media/author sitemaps
     * (e.g. page-sitemap.xml, product-sitemap.xml, wp-sitemap-posts-page-1.xml, tag-sitemap.xml, image-sitemap.xml)
     * without false-matching words like heritage, baggage, stage, pilgrimage, authority, or tagihan.
     */
    private const EXCLUDED_SUB_SITEMAP_REGEX = '/(?:^|[\/_.-])(?:pages?|products?|attachments?|images?|videos?|authors?|post_tag|tags?|categories|category|users?|taxonom(?:y|ies))(?:[\/_.-]|\d+\.xml(?:\.gz)?$|\.xml(?:\.gz)?$|$)/i';

    private const EXCLUDED_ASSET_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'avif', 'bmp', 'tiff',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt',
        'zip', 'rar', '7z', 'tar', 'gz', 'bz2',
        'mp4', 'mp3', 'wav', 'ogg', 'webm', 'avi', 'mov',
        'css', 'js', 'mjs', 'map', 'json', 'xml', 'xsl', 'rss', 'atom',
        'woff', 'woff2', 'ttf', 'eot', 'otf',
    ];

    private const EXCLUDED_PATH_REGEX = '#^/(?:wp-content(?:/|$)|wp-admin(?:/|$)|wp-login\.php$|wp-includes(?:/|$)|wp-json(?:/|$)|feed(?:/|$)|comments/feed(?:/|$)|author(?:/|$)|tag(?:/|$)|category(?:/|$)|attachment(?:/|$)|trackback(?:/|$)|cdn-cgi(?:/|$)|cgi-bin(?:/|$))|/(?:feed|trackback|embed)/?$#i';

    protected ?string $discoveredSitemapUrl = null;

    /**
     * @var array<int, string>
     */
    protected array $discoveredSitemapUrls = [];

    /**
     * @var array<int, int>
     */
    protected array $blockedStatuses = [];

    public function __construct(
        protected SitemapWatcherService $sitemapWatcherService,
        protected SeoTechnicalAuditService $technicalAuditService
    ) {}

    /**
     * Discover Post & Page URLs for a website using 3-layer fallback (stops at first layer with results):
     * Layer 1: Smart Sitemap (direct .xml URL, robots.txt Sitemap:, subpath & standard XML sitemaps)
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
        $rawTargetUrl = trim((string) $website->url);
        $directSitemapUrl = MonitorHttp::isXmlSitemapUrl($rawTargetUrl) ? $rawTargetUrl : null;
        $contentHomeUrl = MonitorHttp::deriveContentHomepageUrl($rawTargetUrl);
        $origin = $this->extractOrigin($rawTargetUrl);
        $baseHost = $this->normalizeHost($rawTargetUrl);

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

        $this->blockedStatuses = [];
        $property = $this->ensurePropertyAndHomepage($website);
        $this->purgeXmlRowsFromProperty($property);

        // Layer 1: Smart Sitemap
        $layer = 'sitemap';
        $layerLabel = 'Lapis 1 (Smart Sitemap)';
        $candidates = $this->trySmartSitemapDiscovery($property, $origin, $baseHost, $maxUrls, $directSitemapUrl, $contentHomeUrl);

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
            $candidates = $this->tryLightweightCrawlerDiscovery($contentHomeUrl, $baseHost, $maxUrls);
        }

        if ($candidates === []) {
            $wafBlocked = in_array(403, $this->blockedStatuses, true) || in_array(429, $this->blockedStatuses, true);

            return [
                'ok' => false,
                'blocked_by_waf' => $wafBlocked,
                'layer' => null,
                'layer_label' => $wafBlocked ? 'Diblokir WAF / Cloudflare (HTTP 403)' : 'Tidak Ada Hasil',
                'discovered' => 0,
                'imported' => 0,
                'updated' => 0,
                'total_urls' => $property->urls()->count(),
                'message' => $wafBlocked
                    ? 'Gagal mengambil daftar URL karena server target memblokir akses (HTTP 403 / Cloudflare WAF terhadap IP hosting). Buka aplikasi dari localhost (127.0.0.1:8000) atau gunakan Import XML / Daftar URL di bawah.'
                    : 'Tidak ditemukan URL Post/Artikel yang dapat diakses dari sitemap, WP REST API, maupun crawl halaman utama. Gunakan Import XML / Daftar URL bila perlu.',
            ];
        }

        $homepageUrl = SeoUrl::normalizeStoredUrl($contentHomeUrl);
        if (! isset($candidates[$homepageUrl]) && $this->isValidContentUrl($homepageUrl, $baseHost)) {
            $candidates[$homepageUrl] = [
                'url' => $homepageUrl,
                'lastmod' => null,
                'priority' => null,
                'in_sitemap' => $layer === 'sitemap',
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
            if (MonitorHttp::isXmlSitemapUrl($normalizedUrl)) {
                continue;
            }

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
        $resolvedSitemap = $this->discoveredSitemapUrl ?: $directSitemapUrl;
        if (! empty($resolvedSitemap) && empty($property->sitemap_url)) {
            $propertyPatch['sitemap_url'] = $resolvedSitemap;
        }
        $mergedSitemaps = array_values(array_unique(array_filter(array_merge(
            $property->extractedSitemapUrls(),
            $this->discoveredSitemapUrls,
            $resolvedSitemap ? [$resolvedSitemap] : []
        ))));
        if ($mergedSitemaps !== []) {
            $propertyPatch['sitemap_urls'] = $mergedSitemaps;
            if (empty($property->sitemap_url)) {
                $propertyPatch['sitemap_url'] = $mergedSitemaps[0];
            }
        }
        $property->update($propertyPatch);

        $totalUrls = $property->urls()->count();
        $sitemapCount = count($mergedSitemaps);
        $sitemapInfo = $sitemapCount > 0 ? sprintf(' dari %d sitemap', $sitemapCount) : '';
        $newUrlInfo = $imported > 0
            ? sprintf('%d URL baru ditambahkan', $imported)
            : 'tidak ada ketambahan URL baru';

        return [
            'ok' => true,
            'layer' => $layer,
            'layer_label' => $layerLabel,
            'discovered' => count($candidates),
            'imported' => $imported,
            'updated' => $updated,
            'total_urls' => $totalUrls,
            'sitemap_urls' => $mergedSitemaps,
            'message' => sprintf(
                'Reload via %s%s selesai: %d URL ditemukan (%s, total %d URL tersimpan).',
                $layerLabel,
                $sitemapInfo,
                count($candidates),
                $newUrlInfo,
                $totalUrls
            ),
        ];
    }

    /**
     * Remove any accidentally stored .xml / .xml.gz sitemap rows from seo_urls for this property.
     */
    public function purgeXmlRowsFromProperty(SeoProperty $property): void
    {
        $xmlIds = SeoUrl::query()
            ->where('seo_property_id', $property->id)
            ->get(['id', 'url'])
            ->filter(static fn (SeoUrl $u): bool => MonitorHttp::isXmlSitemapUrl($u->url))
            ->pluck('id')
            ->all();

        if ($xmlIds !== []) {
            SeoUrl::query()->whereIn('id', $xmlIds)->delete();
        }
    }

    /**
     * Layer 1: Discover Post/Page URLs from direct sitemap URL, robots.txt Sitemap directives,
     * subpath sitemaps, & standard XML sitemaps, skipping non-content sub-sitemaps.
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    protected function trySmartSitemapDiscovery(
        SeoProperty $property,
        string $origin,
        string $baseHost,
        int $maxUrls,
        ?string $directSitemapUrl = null,
        ?string $contentHomeUrl = null
    ): array {
        $this->discoveredSitemapUrl = null;
        $this->discoveredSitemapUrls = [];
        $prioritySitemaps = [];

        foreach ($property->extractedSitemapUrls() as $savedSitemap) {
            $isUserSingleSitemap = ! empty($property->sitemap_url) && trim((string) $property->sitemap_url) === $savedSitemap;
            if ($isUserSingleSitemap || ! $this->isExcludedSubSitemap($savedSitemap)) {
                $prioritySitemaps[] = $savedSitemap;
            }
        }

        if (! empty($directSitemapUrl)) {
            $prioritySitemaps[] = trim($directSitemapUrl);
        }

        if (empty($directSitemapUrl) && empty($property->sitemap_url)) {
            foreach ($this->fetchRobotsSitemapDirectives($origin) as $robotsSitemap) {
                if (! $this->isExcludedSubSitemap($robotsSitemap)) {
                    $prioritySitemaps[] = $robotsSitemap;
                }
            }
        }

        $fallbackSitemaps = [];
        if ($contentHomeUrl !== null) {
            $subPath = trim((string) (parse_url($contentHomeUrl, PHP_URL_PATH) ?: ''), '/');
            if ($subPath !== '') {
                $fallbackSitemaps[] = $origin.'/'.$subPath.'/sitemap.xml';
                $fallbackSitemaps[] = $origin.'/'.$subPath.'/sitemap_index.xml';
            }
        }

        $fallbackSitemaps[] = $origin.'/sitemap_index.xml';
        $fallbackSitemaps[] = $origin.'/wp-sitemap.xml';
        $fallbackSitemaps[] = $origin.'/sitemap.xml';

        $prioritySitemaps = array_values(array_unique(array_filter($prioritySitemaps)));
        $fallbackSitemaps = array_values(array_unique(array_filter(array_diff($fallbackSitemaps, $prioritySitemaps))));
        $explicitSitemaps = array_filter([trim((string) $property->sitemap_url), $directSitemapUrl]);
        $deadline = microtime(true) + 25.0;

        $visited = [];
        $collected = [];

        // Extract from ALL saved / robots.txt / direct sitemaps (supports > 1 sitemap per website)
        foreach ($prioritySitemaps as $rootSitemap) {
            if (microtime(true) >= $deadline || count($collected) >= $maxUrls) {
                break;
            }

            $isExplicit = in_array($rootSitemap, $explicitSitemaps, true);
            if (! $isExplicit && $this->isExcludedSubSitemap($rootSitemap)) {
                continue;
            }

            $beforeCount = count($collected);
            $this->collectSmartSitemapUrls($rootSitemap, 0, 3, $maxUrls, $baseHost, $visited, $collected, $deadline, $isExplicit);

            if (count($collected) > $beforeCount) {
                $this->discoveredSitemapUrl ??= $rootSitemap;
                $this->discoveredSitemapUrls[] = $rootSitemap;
            }
        }

        if ($collected !== [] && count($collected) > 1) {
            $this->discoveredSitemapUrls = array_values(array_unique($this->discoveredSitemapUrls));

            return $collected;
        }

        // Probe standard fallback sitemap paths if priority sitemaps yielded nothing
        foreach ($fallbackSitemaps as $rootSitemap) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $this->collectSmartSitemapUrls($rootSitemap, 0, 3, $maxUrls, $baseHost, $visited, $collected, $deadline, false);

            if ($collected !== []) {
                $this->discoveredSitemapUrl = $rootSitemap;
                $this->discoveredSitemapUrls[] = $rootSitemap;
                $this->discoveredSitemapUrls = array_values(array_unique($this->discoveredSitemapUrls));

                return $collected;
            }
        }

        return [];
    }

    /**
     * Layer 2: WordPress REST API fallback (/wp-json/wp/v2/posts only — excludes pages & media).
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    protected function tryWordPressApiDiscovery(string $origin, string $baseHost, int $maxUrls): array
    {
        $collected = [];
        $maxPages = 5;

        for ($page = 1; $page <= $maxPages; $page++) {
            if (count($collected) >= $maxUrls) {
                break;
            }

            $endpoint = $origin.'/wp-json/wp/v2/posts?per_page=100&_fields=link,modified'
                .($page > 1 ? '&page='.$page : '');

            try {
                $response = MonitorHttp::json(6, 4)->get($endpoint);

                if (! $response->successful()) {
                    if (in_array($response->status(), [403, 429], true) || $response->status() >= 500) {
                        $this->blockedStatuses[] = $response->status();
                    }
                    break;
                }

                $items = $response->json();
                if (! is_array($items) || $items === []) {
                    break;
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

                $totalPages = (int) ($response->header('X-WP-TotalPages') ?: 1);
                if (count($items) < 100 || $page >= $totalPages) {
                    break;
                }
            } catch (Throwable) {
                break;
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
                $response = MonitorHttp::browser(5, 3)->get($pageUrl);

                $status = $response->status();
                if (in_array($status, [403, 429], true) || $status >= 500) {
                    $this->blockedStatuses[] = $status;
                }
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
        array &$collected,
        ?float $deadline = null,
        bool $bypassExclusion = false
    ): void {
        if ($depth > $maxDepth || count($collected) >= $maxUrls || count($visited) >= 35) {
            return;
        }
        if ($deadline !== null && microtime(true) >= $deadline) {
            return;
        }
        if ($sitemapUrl === '' || isset($visited[$sitemapUrl])) {
            return;
        }
        if (! $bypassExclusion && $this->isExcludedSubSitemap($sitemapUrl)) {
            return;
        }
        $visited[$sitemapUrl] = true;

        try {
            $response = MonitorHttp::browser(8, 5)->get($sitemapUrl);

            // Retry once on transient WAF/rate-limit/server errors for root sitemaps
            if ($depth === 0 && ! $response->successful() && in_array($response->status(), [403, 429, 500, 502, 503, 504], true)) {
                usleep(350000);
                $response = MonitorHttp::browser(8, 5)->get($sitemapUrl);
            }

            if (! $response->successful()) {
                if (in_array($response->status(), [403, 429], true) || $response->status() >= 500) {
                    $this->blockedStatuses[] = $response->status();
                }

                return;
            }

            $parsed = $this->sitemapWatcherService->parseSitemapXmlDetailed((string) $response->body(), $sitemapUrl);
            if ($parsed['type'] === 'index') {
                $this->discoveredSitemapUrls[] = $sitemapUrl;
                foreach ($parsed['sitemaps'] as $childSitemap) {
                    if (count($collected) >= $maxUrls || count($visited) >= 35) {
                        break;
                    }
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        break;
                    }
                    $this->collectSmartSitemapUrls($childSitemap, $depth + 1, $maxDepth, $maxUrls, $baseHost, $visited, $collected, $deadline, false);
                }

                return;
            }

            if ($parsed['entries'] !== []) {
                $this->discoveredSitemapUrls[] = $sitemapUrl;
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
            $response = MonitorHttp::browser(4, 2)->get($origin.'/robots.txt');

            if (! $response->successful()) {
                return [];
            }

            $body = (string) $response->body();
            if (preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $body, $matches) !== false) {
                $resolved = [];
                foreach ($matches[1] as $raw) {
                    $trimmed = trim($raw);
                    if ($trimmed === '') {
                        continue;
                    }
                    $url = preg_match('#^https?://#i', $trimmed) === 1
                        ? $trimmed
                        : $this->technicalAuditService->resolveRelativeUrl($origin.'/', $trimmed);
                    if (preg_match('#^https?://#i', $url) === 1) {
                        $resolved[] = $url;
                    }
                }

                return array_values(array_unique($resolved));
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    public function isExcludedSubSitemap(string $sitemapUrl): bool
    {
        $path = strtolower((string) (parse_url($sitemapUrl, PHP_URL_PATH) ?: $sitemapUrl));

        return preg_match(self::EXCLUDED_SUB_SITEMAP_REGEX, $path) === 1;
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
            foreach (['replytocom', 'attachment_id', 'preview', 'share', 'print', 'feed', 'sitemap', 'xml_sitemap'] as $blockedParam) {
                if (array_key_exists($blockedParam, $queryParams)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function ensurePropertyAndHomepage(Website $website): SeoProperty
    {
        $rawUrl = trim((string) $website->url);
        $contentHome = MonitorHttp::deriveContentHomepageUrl($rawUrl);
        $inferredSitemap = MonitorHttp::isXmlSitemapUrl($rawUrl) ? $rawUrl : null;

        $property = SeoProperty::query()->firstOrCreate(
            ['website_id' => $website->id],
            [
                'name' => $website->name,
                'base_url' => rtrim($contentHome, '/'),
                'sitemap_url' => $inferredSitemap,
                'preferred_method' => 'auto',
                'is_active' => true,
                'check_interval_minutes' => max(60, (int) $website->check_interval_minutes),
            ]
        );

        if ($inferredSitemap !== null && empty($property->sitemap_url)) {
            $property->update([
                'sitemap_url' => $inferredSitemap,
                'base_url' => rtrim($contentHome, '/'),
            ]);
            $property = $property->fresh();
        }

        $normalizedHome = SeoUrl::normalizeStoredUrl($contentHome);
        if (! MonitorHttp::isXmlSitemapUrl($normalizedHome)) {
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
        }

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

    /**
     * Extract valid same-domain content URLs from raw sitemap XML or pasted text/TSV lines.
     *
     * @return array<string, array{url: string, lastmod: ?string, priority: ?string, in_sitemap: bool}>
     */
    public function extractCandidatesFromRawInput(string $rawInput, string $websiteUrl, int $maxUrls = 5000): array
    {
        $baseUrl = MonitorHttp::deriveContentHomepageUrl($websiteUrl);
        $baseHost = $this->normalizeHost($baseUrl);
        if ($baseHost === '') {
            return [];
        }

        $candidates = [];
        $trimmed = trim($rawInput);
        if ($trimmed === '') {
            return [];
        }

        if (str_contains($trimmed, '<loc>') || str_contains($trimmed, '<urlset')) {
            $parsed = $this->sitemapWatcherService->parseSitemapXmlDetailed($trimmed, $baseUrl);
            foreach ($parsed['entries'] as $entry) {
                $normalized = $this->sanitizeAndNormalizeUrl($entry['loc'], $baseUrl);
                if ($normalized === null || ! $this->isValidContentUrl($normalized, $baseHost)) {
                    continue;
                }
                $candidates[$normalized] = [
                    'url' => $normalized,
                    'lastmod' => $entry['lastmod'],
                    'priority' => $entry['priority'],
                    'in_sitemap' => true,
                ];
                if (count($candidates) >= $maxUrls) {
                    return $candidates;
                }
            }
        }

        if (preg_match_all('#https?://[^\s"\'<>()]+#i', $trimmed, $matches) !== false) {
            foreach ($matches[0] as $rawUrl) {
                $clean = rtrim($rawUrl, ".,;]");
                $normalized = $this->sanitizeAndNormalizeUrl($clean, $baseUrl);
                if ($normalized === null || ! $this->isValidContentUrl($normalized, $baseHost)) {
                    continue;
                }
                if (! isset($candidates[$normalized])) {
                    $candidates[$normalized] = [
                        'url' => $normalized,
                        'lastmod' => null,
                        'priority' => null,
                        'in_sitemap' => false,
                    ];
                }
                if (count($candidates) >= $maxUrls) {
                    break;
                }
            }
        }

        return $candidates;
    }

    protected function normalizeHost(string $url): string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }
}
