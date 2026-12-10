<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class MonitorHttp
{
    public const BROWSER_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /**
     * Build a resilient browser-compatible HTTP request that passes Cloudflare / Akamai / LiteSpeed WAFs,
     * forces IPv4 to avoid broken dual-stack AAAA timeouts, and transparently decodes gzip/deflate responses.
     *
     * @param  array<string, string>  $extraHeaders
     */
    public static function browser(int $timeout = 10, int $connectTimeout = 5, array $extraHeaders = []): PendingRequest
    {
        return Http::timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withoutVerifying()
            ->withOptions([
                'force_ip_resolve' => 'v4',
                'decode_content' => true,
            ])
            ->withHeaders(array_merge([
                'User-Agent' => self::BROWSER_USER_AGENT,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
                'Accept-Encoding' => 'gzip, deflate',
                'Sec-Fetch-Dest' => 'document',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'none',
                'Sec-Fetch-User' => '?1',
                'Upgrade-Insecure-Requests' => '1',
            ], $extraHeaders));
    }

    /**
     * Build a resilient JSON / API HTTP request (for WP REST API, login probes, and VPS agent endpoints).
     *
     * @param  array<string, string>  $extraHeaders
     */
    public static function json(int $timeout = 8, int $connectTimeout = 4, array $extraHeaders = []): PendingRequest
    {
        return Http::timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withoutVerifying()
            ->withOptions([
                'force_ip_resolve' => 'v4',
                'decode_content' => true,
            ])
            ->withHeaders(array_merge([
                'User-Agent' => self::BROWSER_USER_AGENT,
                'Accept' => 'application/json, text/plain;q=0.9, text/html;q=0.8, */*;q=0.7',
                'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
                'Accept-Encoding' => 'gzip, deflate',
            ], $extraHeaders));
    }

    /**
     * Determine whether a URL points directly to an XML sitemap file rather than a content HTML page.
     */
    public static function isXmlSitemapUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }

        $path = strtolower((string) (parse_url($trimmed, PHP_URL_PATH) ?: ''));
        if ($path !== '' && preg_match('/\.(?:xml|xml\.gz|xsl)$/i', $path) === 1) {
            return true;
        }

        $query = strtolower((string) (parse_url($trimmed, PHP_URL_QUERY) ?: ''));
        if ($query !== '' && preg_match('/(?:^|&)(?:sitemap|xml_sitemap)=/i', $query) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Derive the real content homepage URL when a user pastes a direct sitemap URL (e.g. https://site.com/en-ae/sitemap.xml -> https://site.com/en-ae/).
     */
    public static function deriveContentHomepageUrl(string $url): string
    {
        $trimmed = trim($url);
        if (! self::isXmlSitemapUrl($trimmed)) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['host'])) {
            return $trimmed;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $portSuffix = ($port !== null && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)))
            ? ':'.$port
            : '';
        $origin = $scheme.'://'.$host.$portSuffix;

        $path = (string) ($parts['path'] ?? '/');
        $dir = str_replace('\\', '/', dirname($path));
        $cleanDir = rtrim($dir, '/.');

        if ($cleanDir === '' || preg_match('#^/(?:sitemaps?|xml-?sitemaps?)$#i', $cleanDir) === 1) {
            return $origin.'/';
        }

        return $origin.$cleanDir.'/';
    }
}
