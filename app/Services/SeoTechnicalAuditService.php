<?php

namespace App\Services;

use App\Support\MonitorHttp;
use Illuminate\Support\Facades\Cache;
use SimpleXMLElement;
use Throwable;

class SeoTechnicalAuditService
{
    public function __construct(
        protected ?RobotsAndAiCrawlerService $robotsService = null
    ) {
        $this->robotsService ??= new RobotsAndAiCrawlerService;
    }

    /**
     * Perform a complete technical SEO audit on a target URL:
     * HTTP status, full redirect chain, meta/header robots directives, RFC 9309 robots.txt,
     * HTML + HTTP Link canonical comparison, metadata lengths, and optional sitemap membership.
     *
     * @param  array<string, bool>|null  $sitemapLookup
     * @return array{
     *     http_status: int|null,
     *     final_url: string,
     *     is_redirected: bool,
     *     redirect_hops: int,
     *     redirect_chain: array<int, array{step: int, url: string, status: int, location: string|null}>,
     *     robots_allowed: bool,
     *     robots_rule_detail: string|null,
     *     header_robots: string|null,
     *     has_noindex: bool,
     *     has_nofollow: bool,
     *     has_noarchive: bool,
     *     has_nosnippet: bool,
     *     noindex_source: string|null,
     *     canonical_url: string|null,
     *     html_canonical_url: string|null,
     *     http_canonical_url: string|null,
     *     canonical_status: string,
     *     canonical_matches: bool,
     *     in_sitemap: bool|null,
     *     title: string|null,
     *     title_length: int,
     *     meta_description: string|null,
     *     description_length: int,
     *     has_meta_description: bool,
     *     is_indexable: bool,
     *     blocking_reasons: array<int, string>,
     *     error_message: string|null
     * }
     */
    public function auditUrl(string $url, ?array $sitemapLookup = null): array
    {
        $targetUrl = trim($url);
        $currentUrl = $targetUrl;
        $maxHops = 4;
        $hop = 0;

        $httpStatus = null;
        $finalUrl = $targetUrl;
        $isRedirected = false;
        $redirectChain = [];
        $robotsAllowed = true;
        $robotsRuleDetail = null;
        $headerRobotsRaw = null;
        $hasNoindex = false;
        $hasNofollow = false;
        $hasNoarchive = false;
        $hasNosnippet = false;
        $noindexSource = null;
        $htmlCanonical = null;
        $httpCanonical = null;
        $canonicalUrl = null;
        $canonicalStatus = 'missing';
        $canonicalMatches = true;
        $title = null;
        $titleLength = 0;
        $metaDescription = null;
        $descriptionLength = 0;
        $errorMessage = null;
        $blockingReasons = [];

        try {
            while ($hop <= $maxHops) {
                $response = MonitorHttp::browser(12, 7)
                    ->withoutRedirecting()
                    ->get($currentUrl);

                $httpStatus = $response->status();

                if (in_array($httpStatus, [301, 302, 303, 307, 308], true)) {
                    $location = trim((string) $response->header('Location', ''));
                    $redirectChain[] = [
                        'step' => $hop + 1,
                        'url' => $currentUrl,
                        'status' => $httpStatus,
                        'location' => $location !== '' ? $location : null,
                    ];

                    if ($location === '') {
                        $isRedirected = true;
                        $blockingReasons[] = sprintf('Halaman mengembalikan HTTP %d tanpa header Location.', $httpStatus);
                        break;
                    }

                    $resolved = $this->resolveRelativeUrl($currentUrl, $location);
                    $finalUrl = $resolved;
                    $hop++;

                    if ($this->normalizeForComparison($targetUrl) !== $this->normalizeForComparison($resolved)) {
                        $isRedirected = true;
                    }

                    if ($hop > $maxHops) {
                        $blockingReasons[] = 'Terjadi redirect loop (lebih dari 4 pengalihan berturut-turut).';
                        break;
                    }

                    $currentUrl = $resolved;

                    continue;
                }

                $redirectChain[] = [
                    'step' => $hop + 1,
                    'url' => $currentUrl,
                    'status' => $httpStatus,
                    'location' => null,
                ];

                $headers = $response->headers();
                $headerRobotsRaw = $this->extractRawHeader($headers, 'x-robots-tag');
                $headerRobots = $this->parseHeaderRobots($headers);
                if ($headerRobots['has_noindex']) {
                    $hasNoindex = true;
                    $noindexSource = 'HTTP Header X-Robots-Tag';
                }
                if ($headerRobots['has_nofollow']) {
                    $hasNofollow = true;
                }
                if ($headerRobots['has_noarchive']) {
                    $hasNoarchive = true;
                }
                if ($headerRobots['has_nosnippet']) {
                    $hasNosnippet = true;
                }

                $httpCanonical = $this->extractHttpCanonicalUrl($headers, $finalUrl);

                if ($httpStatus >= 200 && $httpStatus < 300) {
                    $body = (string) $response->body();

                    if (trim($body) === '') {
                        $blockingReasons[] = 'Halaman mengembalikan HTTP 200 namun konten HTML kosong.';
                    } else {
                        $metaRobots = $this->parseHtmlMetaRobots($body);
                        if ($metaRobots['has_noindex']) {
                            $hasNoindex = true;
                            $noindexSource = $noindexSource
                                ? $noindexSource.' & Meta Robots'
                                : 'Meta Tag <meta name="'.$metaRobots['tag_name'].'">';
                        }
                        if ($metaRobots['has_nofollow']) {
                            $hasNofollow = true;
                        }
                        if ($metaRobots['has_noarchive']) {
                            $hasNoarchive = true;
                        }
                        if ($metaRobots['has_nosnippet']) {
                            $hasNosnippet = true;
                        }

                        $htmlCanonical = $this->extractHtmlCanonicalUrl($body, $finalUrl);
                        $canonicalUrl = $htmlCanonical ?? $httpCanonical;

                        $canonicalCheck = $this->classifyCanonical($targetUrl, $htmlCanonical, $httpCanonical);
                        $canonicalStatus = $canonicalCheck['status'];
                        $canonicalMatches = $canonicalCheck['matches'];
                        if (! $canonicalMatches && $canonicalCheck['reason'] !== null) {
                            $blockingReasons[] = $canonicalCheck['reason'];
                        }

                        $title = $this->extractTitle($body);
                        $titleLength = $title !== null ? mb_strlen($title) : 0;
                        $metaDescription = $this->extractMetaDescription($body);
                        $descriptionLength = $metaDescription !== null ? mb_strlen($metaDescription) : 0;
                    }
                } else {
                    $canonicalUrl = $httpCanonical;
                    if ($httpCanonical !== null) {
                        $canonicalCheck = $this->classifyCanonical($targetUrl, null, $httpCanonical);
                        $canonicalStatus = $canonicalCheck['status'];
                        $canonicalMatches = $canonicalCheck['matches'];
                    }
                    $blockingReasons[] = sprintf('Halaman mengembalikan HTTP status %d (bukan 200 OK).', $httpStatus);
                }

                break;
            }
        } catch (Throwable $e) {
            $errorMessage = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? $e->getMessage());
            $blockingReasons[] = 'Koneksi HTTP gagal: '.mb_substr($errorMessage, 0, 180);
        }

        if ($isRedirected) {
            $blockingReasons[] = sprintf('URL mengalami redirect (%d hop) ke %s.', $hop, $finalUrl);
        }

        if ($hasNoindex) {
            $blockingReasons[] = sprintf('Terdeteksi directive noindex (%s).', $noindexSource ?: 'Meta/Header');
        }

        $robotsResult = $this->checkRobotsTxtForUrl($targetUrl);
        $robotsAllowed = $robotsResult['allowed'];
        $robotsRuleDetail = $robotsResult['detail'];
        if (! $robotsAllowed) {
            $blockingReasons[] = $robotsRuleDetail ?: 'URL diblokir oleh aturan pada robots.txt.';
        }

        $inSitemap = null;
        if ($sitemapLookup !== null) {
            $normalizedKey = $this->normalizeForComparison($targetUrl);
            $inSitemap = isset($sitemapLookup[$normalizedKey]);
        }

        $isIndexable = $httpStatus === 200
            && ! $isRedirected
            && ! $hasNoindex
            && $robotsAllowed
            && $canonicalMatches
            && $blockingReasons === [];

        return [
            'http_status' => $httpStatus,
            'final_url' => $finalUrl,
            'is_redirected' => $isRedirected,
            'redirect_hops' => $hop,
            'redirect_chain' => $redirectChain,
            'robots_allowed' => $robotsAllowed,
            'robots_rule_detail' => $robotsRuleDetail,
            'header_robots' => $headerRobotsRaw,
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
            'has_noarchive' => $hasNoarchive,
            'has_nosnippet' => $hasNosnippet,
            'noindex_source' => $noindexSource,
            'canonical_url' => $canonicalUrl,
            'html_canonical_url' => $htmlCanonical,
            'http_canonical_url' => $httpCanonical,
            'canonical_status' => $canonicalStatus,
            'canonical_matches' => $canonicalMatches,
            'in_sitemap' => $inSitemap,
            'title' => $title,
            'title_length' => $titleLength,
            'meta_description' => $metaDescription,
            'description_length' => $descriptionLength,
            'has_meta_description' => $metaDescription !== null,
            'is_indexable' => $isIndexable,
            'blocking_reasons' => array_values(array_unique($blockingReasons)),
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Evaluate whether a URL is allowed by the domain's robots.txt (RFC 9309).
     *
     * @return array{allowed: bool, detail: string|null}
     */
    public function checkRobotsTxtForUrl(string $url): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return ['allowed' => true, 'detail' => null];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $robotsUrl = sprintf('%s://%s%s/robots.txt', $scheme, $host, $port);

        $path = (string) (($parts['path'] ?? '') !== '' ? $parts['path'] : '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $pathWithQuery = $path.$query;

        $cacheKey = 'seo:robots:'.hash('sha256', $robotsUrl);

        /** @var array{status: int|null, body: string} $robotsData */
        $robotsData = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($robotsUrl): array {
            try {
                $response = MonitorHttp::browser(8, 5)->get($robotsUrl);

                return [
                    'status' => $response->status(),
                    'body' => (string) $response->body(),
                ];
            } catch (Throwable) {
                return [
                    'status' => null,
                    'body' => '',
                ];
            }
        });

        $status = $robotsData['status'];
        if ($status === null) {
            return ['allowed' => true, 'detail' => 'robots.txt tidak terjangkau (diasumsikan terbuka).'];
        }

        if ($status >= 500) {
            return ['allowed' => false, 'detail' => sprintf('robots.txt mengembalikan HTTP %d (crawler menahan akses).', $status)];
        }

        if ($status >= 400 || trim($robotsData['body']) === '') {
            return ['allowed' => true, 'detail' => null];
        }

        return $this->evaluateRobotsTxt($robotsData['body'], $pathWithQuery);
    }

    /**
     * Pure RFC 9309 robots.txt evaluator delegating cleanly to RobotsAndAiCrawlerService.
     *
     * @return array{allowed: bool, detail: string|null}
     */
    public function evaluateRobotsTxt(string $robotsTxt, string $pathWithQuery): array
    {
        return $this->robotsService->evaluateForAgent($robotsTxt, $pathWithQuery, 'Googlebot');
    }

    /**
     * Parse X-Robots-Tag HTTP headers cleanly (supports noindex, nofollow, noarchive, nosnippet).
     *
     * @param  array<string, array<int, string>|string>  $headers
     * @return array{has_noindex: bool, has_nofollow: bool, has_noarchive: bool, has_nosnippet: bool}
     */
    public function parseHeaderRobots(array $headers): array
    {
        $values = [];
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) === 'x-robots-tag') {
                if (is_array($val)) {
                    array_push($values, ...$val);
                } else {
                    $values[] = (string) $val;
                }
            }
        }

        $hasNoindex = false;
        $hasNofollow = false;
        $hasNoarchive = false;
        $hasNosnippet = false;

        foreach ($values as $headerValue) {
            $segments = array_map('trim', explode(',', strtolower($headerValue)));
            foreach ($segments as $segment) {
                if ($segment === '') {
                    continue;
                }

                $directivePart = $segment;
                if (str_contains($segment, ':')) {
                    [$botName, $directive] = array_map('trim', explode(':', $segment, 2));
                    if (! in_array($botName, ['googlebot', 'all', '*'], true)) {
                        continue;
                    }
                    $directivePart = $directive;
                }

                $tokens = preg_split('/[\s;]+/', $directivePart) ?: [];
                if (in_array('noindex', $tokens, true) || in_array('none', $tokens, true)) {
                    $hasNoindex = true;
                }
                if (in_array('nofollow', $tokens, true) || in_array('none', $tokens, true)) {
                    $hasNofollow = true;
                }
                if (in_array('noarchive', $tokens, true)) {
                    $hasNoarchive = true;
                }
                if (in_array('nosnippet', $tokens, true)) {
                    $hasNosnippet = true;
                }
            }
        }

        return [
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
            'has_noarchive' => $hasNoarchive,
            'has_nosnippet' => $hasNosnippet,
        ];
    }

    /**
     * Parse <meta name="robots"> and <meta name="googlebot"> regardless of attribute ordering.
     *
     * @return array{has_noindex: bool, has_nofollow: bool, has_noarchive: bool, has_nosnippet: bool, tag_name: string|null}
     */
    public function parseHtmlMetaRobots(string $html): array
    {
        $hasNoindex = false;
        $hasNofollow = false;
        $hasNoarchive = false;
        $hasNosnippet = false;
        $tagName = null;

        if (preg_match_all('/<meta\b[^>]*>/i', $html, $matches) > 0) {
            foreach ($matches[0] as $metaTag) {
                $name = $this->extractHtmlAttribute($metaTag, 'name');
                if ($name === null) {
                    continue;
                }

                $lowerName = strtolower(trim($name));
                if (! in_array($lowerName, ['robots', 'googlebot'], true)) {
                    continue;
                }

                $content = $this->extractHtmlAttribute($metaTag, 'content');
                if ($content === null) {
                    continue;
                }

                $tokens = preg_split('/[\s,;]+/', strtolower(trim($content))) ?: [];
                if (in_array('noindex', $tokens, true) || in_array('none', $tokens, true)) {
                    $hasNoindex = true;
                    $tagName = $lowerName;
                }
                if (in_array('nofollow', $tokens, true) || in_array('none', $tokens, true)) {
                    $hasNofollow = true;
                }
                if (in_array('noarchive', $tokens, true)) {
                    $hasNoarchive = true;
                }
                if (in_array('nosnippet', $tokens, true)) {
                    $hasNosnippet = true;
                }
            }
        }

        return [
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
            'has_noarchive' => $hasNoarchive,
            'has_nosnippet' => $hasNosnippet,
            'tag_name' => $tagName,
        ];
    }

    /**
     * Extract canonical URL from HTML <link rel="canonical"> or HTTP Link header.
     *
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function extractCanonicalUrl(string $html, array $headers, string $baseUrl): ?string
    {
        return $this->extractHtmlCanonicalUrl($html, $baseUrl)
            ?? $this->extractHttpCanonicalUrl($headers, $baseUrl);
    }

    public function extractHtmlCanonicalUrl(string $html, string $baseUrl): ?string
    {
        if (preg_match_all('/<link\b[^>]*>/i', $html, $matches) > 0) {
            foreach ($matches[0] as $linkTag) {
                $rel = $this->extractHtmlAttribute($linkTag, 'rel');
                if ($rel === null) {
                    continue;
                }

                $relTokens = preg_split('/\s+/', strtolower(trim($rel))) ?: [];
                if (! in_array('canonical', $relTokens, true)) {
                    continue;
                }

                $href = $this->extractHtmlAttribute($linkTag, 'href');
                if ($href !== null && trim($href) !== '') {
                    return $this->resolveRelativeUrl($baseUrl, trim($href));
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function extractHttpCanonicalUrl(array $headers, string $baseUrl): ?string
    {
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) !== 'link') {
                continue;
            }

            $items = is_array($val) ? $val : [(string) $val];
            foreach ($items as $linkHeader) {
                if (preg_match('/<([^>]+)>\s*;\s*[^;]*rel=["\']?[^"\']*canonical/i', $linkHeader, $m) === 1) {
                    return $this->resolveRelativeUrl($baseUrl, trim($m[1]));
                }
            }
        }

        return null;
    }

    /**
     * Classify canonical against target URL (valid self-referencing vs mismatch vs missing).
     * Note: checks exact normalized string equality (preserving trailing slash distinction on non-root paths).
     *
     * @return array{status: string, matches: bool, reason: string|null}
     */
    protected function classifyCanonical(string $targetUrl, ?string $htmlCanonical, ?string $httpCanonical): array
    {
        if ($htmlCanonical === null && $httpCanonical === null) {
            return ['status' => 'missing', 'matches' => true, 'reason' => null];
        }

        $targetStrict = $this->normalizeCanonicalStrict($targetUrl);

        if ($htmlCanonical !== null && $this->normalizeCanonicalStrict($htmlCanonical) !== $targetStrict) {
            return [
                'status' => 'mismatch',
                'matches' => false,
                'reason' => sprintf('Tag HTML canonical menunjuk ke URL lain (%s).', $htmlCanonical),
            ];
        }

        if ($httpCanonical !== null && $this->normalizeCanonicalStrict($httpCanonical) !== $targetStrict) {
            return [
                'status' => 'mismatch',
                'matches' => false,
                'reason' => sprintf('HTTP Header Link canonical menunjuk ke URL lain (%s).', $httpCanonical),
            ];
        }

        return ['status' => 'valid', 'matches' => true, 'reason' => null];
    }

    /**
     * Fetch and parse an XML sitemap (including nested <sitemapindex> feeds & .xml.gz) safely.
     *
     * @return array<int, string>
     */
    public function fetchSitemapUrls(string $sitemapUrl, int $maxDepth = 2, int $maxUrls = 2000): array
    {
        $visited = [];
        $collected = [];

        $this->collectSitemapRecursive(trim($sitemapUrl), 0, $maxDepth, $maxUrls, $visited, $collected);

        return array_values(array_unique($collected));
    }

    /**
     * Parse sitemap XML string into child sitemap URLs and page URLs (resolving relative <loc> values against $baseUrl).
     *
     * @return array{type: string, urls: array<int, string>}
     */
    public function parseSitemapXml(string $xmlContent, ?string $baseUrl = null): array
    {
        $decoded = str_starts_with($xmlContent, "\x1f\x8b")
            ? (@gzdecode($xmlContent) ?: $xmlContent)
            : $xmlContent;

        $cleaned = preg_replace('/^\xEF\xBB\xBF/', '', trim($decoded)) ?? trim($decoded);
        $cleaned = preg_replace('#<script\b[^>]*>(?:.*?</script>)?|<script\b[^>]*/\s*>#is', '', $cleaned) ?? $cleaned;

        $resolveLoc = function (string $rawLoc) use ($baseUrl): ?string {
            $loc = trim(html_entity_decode($rawLoc, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            if ($loc === '') {
                return null;
            }
            if (preg_match('#^https?://#i', $loc) === 1) {
                return $loc;
            }
            if ($baseUrl !== null && trim($baseUrl) !== '') {
                $resolved = $this->resolveRelativeUrl($baseUrl, $loc);

                return preg_match('#^https?://#i', $resolved) === 1 ? $resolved : null;
            }

            return null;
        };

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($cleaned, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            if (! $xml instanceof SimpleXMLElement) {
                if (preg_match('#<(?:\w+:)?(sitemapindex|urlset)\b#i', $cleaned, $rootMatch) === 1) {
                    $urls = [];
                    if (preg_match_all('#<(?:\w+:)?loc\b[^>]*>(.*?)</(?:\w+:)?loc>#is', $cleaned, $locMatches) > 0) {
                        foreach ($locMatches[1] as $rawLoc) {
                            $resolved = $resolveLoc((string) $rawLoc);
                            if ($resolved !== null) {
                                $urls[] = $resolved;
                            }
                        }
                    }

                    return [
                        'type' => strtolower($rootMatch[1]) === 'sitemapindex' ? 'index' : 'urlset',
                        'urls' => array_values(array_unique($urls)),
                    ];
                }

                return ['type' => 'invalid', 'urls' => []];
            }

            $rootName = strtolower($xml->getName());
            $locNodes = $xml->xpath('//*[local-name()="loc"]') ?: [];
            $urls = [];

            foreach ($locNodes as $node) {
                $resolved = $resolveLoc((string) $node);
                if ($resolved !== null) {
                    $urls[] = $resolved;
                }
            }

            return [
                'type' => $rootName === 'sitemapindex' ? 'index' : 'urlset',
                'urls' => array_values(array_unique($urls)),
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Build a normalized lookup set for fast O(1) URL comparisons.
     *
     * @param  array<int, string>  $urls
     * @return array<string, bool>
     */
    public function buildNormalizedLookup(array $urls): array
    {
        $lookup = [];
        foreach ($urls as $url) {
            $lookup[$this->normalizeForComparison($url)] = true;
        }

        return $lookup;
    }

    /**
     * Normalize URL for general comparison (scheme/host/path/query).
     */
    public function normalizeForComparison(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $portSuffix = ($port !== null && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)))
            ? ':'.$port
            : '';

        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$portSuffix.$path.$query;
    }

    /**
     * Strict canonical equality preserving non-root trailing slashes.
     */
    protected function normalizeCanonicalStrict(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $portSuffix = ($port !== null && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)))
            ? ':'.$port
            : '';
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$portSuffix.$path.$query;
    }

    /**
     * @param  array<string, bool>  $visited
     * @param  array<int, string>  $collected
     */
    protected function collectSitemapRecursive(
        string $sitemapUrl,
        int $depth,
        int $maxDepth,
        int $maxUrls,
        array &$visited,
        array &$collected
    ): void {
        if ($depth > $maxDepth || count($collected) >= $maxUrls) {
            return;
        }

        if ($sitemapUrl === '' || isset($visited[$sitemapUrl])) {
            return;
        }
        $visited[$sitemapUrl] = true;

        try {
            $response = MonitorHttp::browser(12, 7)->get($sitemapUrl);

            if (! $response->successful()) {
                return;
            }

            $parsed = $this->parseSitemapXml((string) $response->body(), $sitemapUrl);
            if ($parsed['type'] === 'index') {
                foreach ($parsed['urls'] as $childSitemap) {
                    if (count($collected) >= $maxUrls) {
                        break;
                    }
                    $this->collectSitemapRecursive($childSitemap, $depth + 1, $maxDepth, $maxUrls, $visited, $collected);
                }

                return;
            }

            foreach ($parsed['urls'] as $pageUrl) {
                if (count($collected) >= $maxUrls) {
                    break;
                }
                $collected[] = $pageUrl;
            }
        } catch (Throwable) {
            return;
        }
    }

    /**
     * @param  array<string, array<int, string>|string>  $headers
     */
    protected function extractRawHeader(array $headers, string $headerName): ?string
    {
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) === strtolower($headerName)) {
                $joined = is_array($val) ? implode(', ', $val) : (string) $val;
                $trimmed = trim($joined);

                return $trimmed !== '' ? mb_substr($trimmed, 0, 250) : null;
            }
        }

        return null;
    }

    protected function extractHtmlAttribute(string $tagHtml, string $attribute): ?string
    {
        $pattern = sprintf('/\b%s\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', preg_quote($attribute, '/'));
        if (preg_match($pattern, $tagHtml, $matches) === 1) {
            return html_entity_decode($matches[1] !== '' ? $matches[1] : ($matches[2] !== '' ? $matches[2] : ($matches[3] ?? '')), ENT_QUOTES | ENT_HTML5);
        }

        return null;
    }

    protected function extractTitle(string $html): ?string
    {
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $matches) === 1) {
            $clean = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5)) ?? '');

            return $clean !== '' ? mb_substr($clean, 0, 200) : null;
        }

        return null;
    }

    protected function extractMetaDescription(string $html): ?string
    {
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $matches) > 0) {
            foreach ($matches[0] as $metaTag) {
                $name = $this->extractHtmlAttribute($metaTag, 'name');
                if ($name !== null && strtolower(trim($name)) === 'description') {
                    $content = $this->extractHtmlAttribute($metaTag, 'content');
                    $clean = $content !== null ? trim(preg_replace('/\s+/', ' ', $content) ?? $content) : '';

                    return $clean !== '' ? $clean : null;
                }
            }
        }

        return null;
    }

    public function resolveRelativeUrl(string $baseUrl, string $location): string
    {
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

        $basePath = (string) parse_url($baseUrl, PHP_URL_PATH);
        $dir = rtrim(str_replace('\\', '/', dirname($basePath ?: '/')), '/');

        return $origin.($dir !== '' ? $dir : '').'/'.ltrim($location, './');
    }
}
