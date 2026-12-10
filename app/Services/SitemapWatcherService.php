<?php

namespace App\Services;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Support\MonitorHttp;
use SimpleXMLElement;
use Throwable;

class SitemapWatcherService
{
    public function __construct(
        protected SeoTechnicalAuditService $technicalAuditService
    ) {}

    /**
     * Sync URLs from an SEO property's XML sitemap (nested sitemapindex, urlset, or .xml.gz),
     * storing lastmod & priority and flagging URLs removed from the live sitemap.
     *
     * @return array{imported: int, updated: int, removed: int, total_found: int, error: string|null}
     */
    public function syncPropertySitemap(SeoProperty $property): array
    {
        $sitemapUrl = trim((string) ($property->sitemap_url ?: rtrim($property->base_url, '/').'/sitemap.xml'));
        $fetched = $this->fetchSitemapEntries($sitemapUrl);

        if (! $fetched['ok'] || $fetched['entries'] === []) {
            return [
                'imported' => 0,
                'updated' => 0,
                'removed' => 0,
                'total_found' => 0,
                'error' => $fetched['error'] ?? sprintf('Tidak ada URL ditemukan pada sitemap %s (atau sitemap tidak dapat diakses).', $sitemapUrl),
            ];
        }

        $imported = 0;
        $updated = 0;
        $seenHashes = [];

        foreach ($fetched['entries'] as $entry) {
            $normalizedUrl = SeoUrl::normalizeStoredUrl($entry['loc']);
            $urlHash = SeoUrl::makeUrlHash($normalizedUrl);
            $seenHashes[$urlHash] = true;

            $existing = SeoUrl::query()
                ->where('seo_property_id', $property->id)
                ->where('url_hash', $urlHash)
                ->first();

            if ($existing) {
                $changed = ! $existing->in_sitemap
                    || $existing->is_removed_from_sitemap
                    || $existing->sitemap_lastmod !== $entry['lastmod']
                    || $existing->sitemap_priority !== $entry['priority'];

                if ($changed) {
                    $existing->update([
                        'in_sitemap' => true,
                        'is_removed_from_sitemap' => false,
                        'sitemap_lastmod' => $entry['lastmod'],
                        'sitemap_priority' => $entry['priority'],
                    ]);
                    $updated++;
                }

                continue;
            }

            SeoUrl::query()->create([
                'seo_property_id' => $property->id,
                'url' => $normalizedUrl,
                'url_hash' => $urlHash,
                'source' => 'sitemap',
                'index_status' => 'pending',
                'is_indexable' => true,
                'in_sitemap' => true,
                'is_removed_from_sitemap' => false,
                'sitemap_lastmod' => $entry['lastmod'],
                'sitemap_priority' => $entry['priority'],
            ]);
            $imported++;
        }

        // Flag URLs previously recorded in sitemap that no longer appear in the live sitemap
        $removed = SeoUrl::query()
            ->where('seo_property_id', $property->id)
            ->where('in_sitemap', true)
            ->where('is_removed_from_sitemap', false)
            ->whereNotIn('url_hash', array_keys($seenHashes))
            ->update([
                'is_removed_from_sitemap' => true,
                'in_sitemap' => false,
            ]);

        $property->update([
            'sitemap_url' => $property->sitemap_url ?: $sitemapUrl,
            'last_synced_at' => now(),
        ]);

        return [
            'imported' => $imported,
            'updated' => $updated,
            'removed' => (int) $removed,
            'total_found' => count($fetched['entries']),
            'error' => null,
        ];
    }

    /**
     * Fetch & parse sitemap URLs recursively, including <lastmod> and <priority>.
     *
     * @return array{
     *     ok: bool,
     *     entries: array<int, array{loc: string, lastmod: string|null, priority: string|null}>,
     *     error: string|null
     * }
     */
    public function fetchSitemapEntries(string $sitemapUrl, int $maxDepth = 2, int $maxUrls = 2000): array
    {
        $visited = [];
        $collected = [];
        $errors = [];

        $this->collectEntriesRecursive(trim($sitemapUrl), 0, $maxDepth, $maxUrls, $visited, $collected, $errors);

        if ($collected === [] && $errors !== []) {
            return [
                'ok' => false,
                'entries' => [],
                'error' => $errors[0],
            ];
        }

        // Deduplicate by normalized URL keeping first entry metadata
        $unique = [];
        foreach ($collected as $entry) {
            $key = $this->technicalAuditService->normalizeForComparison($entry['loc']);
            if (! isset($unique[$key])) {
                $unique[$key] = $entry;
            }
        }

        return [
            'ok' => true,
            'entries' => array_values($unique),
            'error' => null,
        ];
    }

    /**
     * Parse XML (or gzipped XML) into index child links or <url> entries with metadata,
     * resolving relative <loc> paths against $baseUrl when provided.
     *
     * @return array{
     *     type: string,
     *     sitemaps: array<int, string>,
     *     entries: array<int, array{loc: string, lastmod: string|null, priority: string|null}>
     * }
     */
    public function parseSitemapXmlDetailed(string $rawContent, ?string $baseUrl = null): array
    {
        $decoded = str_starts_with($rawContent, "\x1f\x8b")
            ? (@gzdecode($rawContent) ?: $rawContent)
            : $rawContent;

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
                $resolved = $this->technicalAuditService->resolveRelativeUrl($baseUrl, $loc);

                return preg_match('#^https?://#i', $resolved) === 1 ? $resolved : null;
            }

            return null;
        };

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($cleaned, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            if (! $xml instanceof SimpleXMLElement) {
                return $this->fallbackRegexSitemapParse($cleaned, $resolveLoc);
            }

            $rootName = strtolower($xml->getName());
            if ($rootName === 'sitemapindex') {
                $sitemaps = [];
                $locNodes = $xml->xpath('//*[local-name()="sitemap"]/*[local-name()="loc"]') ?: [];
                foreach ($locNodes as $node) {
                    $resolved = $resolveLoc((string) $node);
                    if ($resolved !== null) {
                        $sitemaps[] = $resolved;
                    }
                }

                return [
                    'type' => 'index',
                    'sitemaps' => array_values(array_unique($sitemaps)),
                    'entries' => [],
                ];
            }

            $entries = [];
            $urlNodes = $xml->xpath('//*[local-name()="url"]') ?: [];
            foreach ($urlNodes as $urlNode) {
                $locList = $urlNode->xpath('./*[local-name()="loc"]') ?: [];
                $rawLoc = isset($locList[0]) ? (string) $locList[0] : '';
                $loc = $resolveLoc($rawLoc);
                if ($loc === null) {
                    continue;
                }

                $lastmodList = $urlNode->xpath('./*[local-name()="lastmod"]') ?: [];
                $priorityList = $urlNode->xpath('./*[local-name()="priority"]') ?: [];

                $lastmod = isset($lastmodList[0]) ? trim((string) $lastmodList[0]) : '';
                $priority = isset($priorityList[0]) ? trim((string) $priorityList[0]) : '';

                $entries[] = [
                    'loc' => $loc,
                    'lastmod' => $lastmod !== '' ? mb_substr($lastmod, 0, 60) : null,
                    'priority' => $priority !== '' ? mb_substr($priority, 0, 12) : null,
                ];
            }

            return [
                'type' => 'urlset',
                'sitemaps' => [],
                'entries' => $entries,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Fallback regex extractor when an XML sitemap contains unescaped ampersands that fail SimpleXML.
     *
     * @param  callable(string): (?string)  $resolveLoc
     * @return array{
     *     type: string,
     *     sitemaps: array<int, string>,
     *     entries: array<int, array{loc: string, lastmod: string|null, priority: string|null}>
     * }
     */
    protected function fallbackRegexSitemapParse(string $cleanedXml, callable $resolveLoc): array
    {
        if (preg_match('#<(?:\w+:)?(sitemapindex|urlset)\b#i', $cleanedXml, $rootMatch) !== 1) {
            return ['type' => 'invalid', 'sitemaps' => [], 'entries' => []];
        }

        if (strtolower($rootMatch[1]) === 'sitemapindex') {
            $sitemaps = [];
            if (preg_match_all('#<(?:\w+:)?sitemap\b[^>]*>.*?<(?:\w+:)?loc\b[^>]*>(.*?)</(?:\w+:)?loc>.*?</(?:\w+:)?sitemap>#is', $cleanedXml, $matches) > 0) {
                foreach ($matches[1] as $rawLoc) {
                    $resolved = $resolveLoc((string) $rawLoc);
                    if ($resolved !== null) {
                        $sitemaps[] = $resolved;
                    }
                }
            }

            return [
                'type' => 'index',
                'sitemaps' => array_values(array_unique($sitemaps)),
                'entries' => [],
            ];
        }

        $entries = [];
        if (preg_match_all('#<(?:\w+:)?url\b[^>]*>(.*?)</(?:\w+:)?url>#is', $cleanedXml, $urlBlocks) > 0) {
            foreach ($urlBlocks[1] as $block) {
                if (preg_match('#<(?:\w+:)?loc\b[^>]*>(.*?)</(?:\w+:)?loc>#is', $block, $locMatch) !== 1) {
                    continue;
                }
                $loc = $resolveLoc((string) $locMatch[1]);
                if ($loc === null) {
                    continue;
                }

                $lastmod = preg_match('#<(?:\w+:)?lastmod\b[^>]*>(.*?)</(?:\w+:)?lastmod>#is', $block, $lm) === 1
                    ? trim((string) $lm[1])
                    : '';
                $priority = preg_match('#<(?:\w+:)?priority\b[^>]*>(.*?)</(?:\w+:)?priority>#is', $block, $pr) === 1
                    ? trim((string) $pr[1])
                    : '';

                $entries[] = [
                    'loc' => $loc,
                    'lastmod' => $lastmod !== '' ? mb_substr($lastmod, 0, 60) : null,
                    'priority' => $priority !== '' ? mb_substr($priority, 0, 12) : null,
                ];
            }
        }

        return [
            'type' => 'urlset',
            'sitemaps' => [],
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<string, bool>  $visited
     * @param  array<int, array{loc: string, lastmod: string|null, priority: string|null}>  $collected
     * @param  array<int, string>  $errors
     */
    protected function collectEntriesRecursive(
        string $sitemapUrl,
        int $depth,
        int $maxDepth,
        int $maxUrls,
        array &$visited,
        array &$collected,
        array &$errors
    ): void {
        if ($depth > $maxDepth || count($collected) >= $maxUrls || $sitemapUrl === '' || isset($visited[$sitemapUrl])) {
            return;
        }
        $visited[$sitemapUrl] = true;

        try {
            $response = MonitorHttp::browser(12, 7)->get($sitemapUrl);

            if (! $response->successful()) {
                $errors[] = sprintf('Gagal memuat sitemap %s (HTTP %d).', $sitemapUrl, $response->status());

                return;
            }

            $parsed = $this->parseSitemapXmlDetailed((string) $response->body(), $sitemapUrl);
            if ($parsed['type'] === 'invalid') {
                $errors[] = sprintf('Format XML sitemap %s tidak valid.', $sitemapUrl);

                return;
            }

            if ($parsed['type'] === 'index') {
                foreach ($parsed['sitemaps'] as $childUrl) {
                    if (count($collected) >= $maxUrls) {
                        break;
                    }
                    $this->collectEntriesRecursive($childUrl, $depth + 1, $maxDepth, $maxUrls, $visited, $collected, $errors);
                }

                return;
            }

            foreach ($parsed['entries'] as $entry) {
                if (count($collected) >= $maxUrls) {
                    break;
                }
                $collected[] = $entry;
            }
        } catch (Throwable $e) {
            $errors[] = sprintf('Gagal mengakses sitemap %s: %s', $sitemapUrl, mb_substr($e->getMessage(), 0, 140));
        }
    }
}
