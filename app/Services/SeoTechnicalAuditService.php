<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;
use Throwable;

class SeoTechnicalAuditService
{
    /**
     * Perform a complete technical SEO audit on a target URL:
     * HTTP status, redirect chain, meta/header robots noindex, robots.txt, canonical,
     * metadata, and optional sitemap membership.
     *
     * @param  array<string, bool>|null  $sitemapLookup
     * @return array{
     *     http_status: int|null,
     *     final_url: string,
     *     is_redirected: bool,
     *     redirect_hops: int,
     *     robots_allowed: bool,
     *     robots_rule_detail: string|null,
     *     has_noindex: bool,
     *     has_nofollow: bool,
     *     noindex_source: string|null,
     *     canonical_url: string|null,
     *     canonical_matches: bool,
     *     in_sitemap: bool|null,
     *     title: string|null,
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
        $robotsAllowed = true;
        $robotsRuleDetail = null;
        $hasNoindex = false;
        $hasNofollow = false;
        $noindexSource = null;
        $canonicalUrl = null;
        $canonicalMatches = true;
        $title = null;
        $hasMetaDescription = false;
        $errorMessage = null;
        $blockingReasons = [];

        try {
            while ($hop <= $maxHops) {
                $response = Http::timeout(12)
                    ->connectTimeout(7)
                    ->withoutRedirecting()
                    ->withoutVerifying()
                    ->withHeaders([
                        'User-Agent' => 'ArdataSeoMonitor/1.0 (+PT Ardata Media SEO Audit)',
                        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    ])
                    ->get($currentUrl);

                $httpStatus = $response->status();

                if (in_array($httpStatus, [301, 302, 303, 307, 308], true)) {
                    $location = trim((string) $response->header('Location', ''));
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

                $headers = $response->headers();
                $headerRobots = $this->parseHeaderRobots($headers);
                if ($headerRobots['has_noindex']) {
                    $hasNoindex = true;
                    $noindexSource = 'HTTP Header X-Robots-Tag';
                }
                if ($headerRobots['has_nofollow']) {
                    $hasNofollow = true;
                }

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

                        $canonicalUrl = $this->extractCanonicalUrl($body, $headers, $finalUrl);
                        if ($canonicalUrl !== null) {
                            $canonicalMatches = $this->normalizeForComparison($canonicalUrl) === $this->normalizeForComparison($targetUrl);
                            if (! $canonicalMatches) {
                                $blockingReasons[] = sprintf('Tag canonical menunjuk ke URL lain (%s).', $canonicalUrl);
                            }
                        }

                        $title = $this->extractTitle($body);
                        $hasMetaDescription = $this->hasMetaDescription($body);
                    }
                } else {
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
            'robots_allowed' => $robotsAllowed,
            'robots_rule_detail' => $robotsRuleDetail,
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
            'noindex_source' => $noindexSource,
            'canonical_url' => $canonicalUrl,
            'canonical_matches' => $canonicalMatches,
            'in_sitemap' => $inSitemap,
            'title' => $title,
            'has_meta_description' => $hasMetaDescription,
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
                $response = Http::timeout(8)
                    ->connectTimeout(5)
                    ->withoutVerifying()
                    ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0'])
                    ->get($robotsUrl);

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
     * Pure RFC 9309 robots.txt evaluator supporting Googlebot vs wildcard blocks,
     * Allow/Disallow longest-match precedence, wildcards (*), and $ end anchors.
     *
     * @return array{allowed: bool, detail: string|null}
     */
    public function evaluateRobotsTxt(string $robotsTxt, string $pathWithQuery): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $robotsTxt) ?: [];

        $groups = [];
        $currentAgents = [];
        $currentRules = [];
        $seenRuleInGroup = false;

        foreach ($lines as $rawLine) {
            $commentPos = strpos($rawLine, '#');
            $cleanLine = trim($commentPos !== false ? substr($rawLine, 0, $commentPos) : $rawLine);

            if ($cleanLine === '' || ! str_contains($cleanLine, ':')) {
                continue;
            }

            [$directiveRaw, $valueRaw] = explode(':', $cleanLine, 2);
            $directive = strtolower(trim($directiveRaw));
            $value = trim($valueRaw);

            if ($directive === 'user-agent') {
                if ($seenRuleInGroup && $currentAgents !== []) {
                    $groups[] = ['agents' => $currentAgents, 'rules' => $currentRules];
                    $currentAgents = [];
                    $currentRules = [];
                    $seenRuleInGroup = false;
                }

                $agent = strtolower($value);
                if ($agent !== '') {
                    $currentAgents[] = $agent;
                }

                continue;
            }

            if (in_array($directive, ['allow', 'disallow'], true) && $currentAgents !== []) {
                $seenRuleInGroup = true;
                if ($directive === 'disallow' && $value === '') {
                    continue;
                }

                $currentRules[] = [
                    'type' => $directive,
                    'pattern' => $value,
                ];
            }
        }

        if ($currentAgents !== []) {
            $groups[] = ['agents' => $currentAgents, 'rules' => $currentRules];
        }

        $googlebotRules = [];
        $wildcardRules = [];

        foreach ($groups as $group) {
            if (in_array('googlebot', $group['agents'], true)) {
                array_push($googlebotRules, ...$group['rules']);
            } elseif (in_array('*', $group['agents'], true)) {
                array_push($wildcardRules, ...$group['rules']);
            }
        }

        $activeRules = $googlebotRules !== [] ? $googlebotRules : $wildcardRules;
        if ($activeRules === []) {
            return ['allowed' => true, 'detail' => null];
        }

        $bestMatch = null;
        foreach ($activeRules as $rule) {
            $pattern = $rule['pattern'];
            if ($pattern === '') {
                continue;
            }

            if (! $this->matchesRobotsPattern($pattern, $pathWithQuery)) {
                continue;
            }

            $patternLen = strlen($pattern);
            if (
                $bestMatch === null
                || $patternLen > $bestMatch['len']
                || ($patternLen === $bestMatch['len'] && $rule['type'] === 'allow')
            ) {
                $bestMatch = [
                    'type' => $rule['type'],
                    'pattern' => $pattern,
                    'len' => $patternLen,
                ];
            }
        }

        if ($bestMatch !== null && $bestMatch['type'] === 'disallow') {
            return [
                'allowed' => false,
                'detail' => sprintf('Diblokir oleh robots.txt (Disallow: %s).', $bestMatch['pattern']),
            ];
        }

        return ['allowed' => true, 'detail' => null];
    }

    /**
     * Parse X-Robots-Tag HTTP headers cleanly (supports bot-scoped directives like "googlebot: noindex").
     *
     * @param  array<string, array<int, string>|string>  $headers
     * @return array{has_noindex: bool, has_nofollow: bool}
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
            }
        }

        return [
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
        ];
    }

    /**
     * Parse <meta name="robots"> and <meta name="googlebot"> regardless of attribute ordering.
     *
     * @return array{has_noindex: bool, has_nofollow: bool, tag_name: string|null}
     */
    public function parseHtmlMetaRobots(string $html): array
    {
        $hasNoindex = false;
        $hasNofollow = false;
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
            }
        }

        return [
            'has_noindex' => $hasNoindex,
            'has_nofollow' => $hasNofollow,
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
     * Fetch and parse an XML sitemap (including nested <sitemapindex> feeds) safely.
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
     * Parse sitemap XML string into child sitemap URLs and page URLs.
     *
     * @return array{type: string, urls: array<int, string>}
     */
    public function parseSitemapXml(string $xmlContent): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if (! $xml instanceof SimpleXMLElement) {
                return ['type' => 'invalid', 'urls' => []];
            }

            $rootName = strtolower($xml->getName());
            $locNodes = $xml->xpath('//*[local-name()="loc"]') ?: [];
            $urls = [];

            foreach ($locNodes as $node) {
                $loc = trim((string) $node);
                if ($loc !== '' && preg_match('#^https?://#i', $loc) === 1) {
                    $urls[] = $loc;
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
     * Normalize URL for accurate SEO equality comparison (scheme/host/path/query).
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
            $response = Http::timeout(12)
                ->connectTimeout(7)
                ->withoutVerifying()
                ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0 (+Sitemap Sync)'])
                ->get($sitemapUrl);

            if (! $response->successful()) {
                return;
            }

            $parsed = $this->parseSitemapXml((string) $response->body());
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

    protected function matchesRobotsPattern(string $pattern, string $pathWithQuery): bool
    {
        $endsWithDollar = str_ends_with($pattern, '$');
        $raw = $endsWithDollar ? substr($pattern, 0, -1) : $pattern;

        $segments = explode('*', $raw);
        $escapedSegments = array_map(
            static fn (string $seg): string => preg_quote($seg, '#'),
            $segments
        );
        $regex = '#^'.implode('.*', $escapedSegments).($endsWithDollar ? '$' : '').'#';

        return preg_match($regex, $pathWithQuery) === 1;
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

    protected function hasMetaDescription(string $html): bool
    {
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $matches) > 0) {
            foreach ($matches[0] as $metaTag) {
                $name = $this->extractHtmlAttribute($metaTag, 'name');
                if ($name !== null && strtolower(trim($name)) === 'description') {
                    $content = $this->extractHtmlAttribute($metaTag, 'content');

                    return $content !== null && trim($content) !== '';
                }
            }
        }

        return false;
    }

    protected function resolveRelativeUrl(string $baseUrl, string $location): string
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
