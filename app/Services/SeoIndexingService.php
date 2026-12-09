<?php

namespace App\Services;

use App\Models\MonitoringLog;
use App\Models\Website;
use Illuminate\Support\Facades\Http;
use Throwable;

class SeoIndexingService
{
    public function __construct(
        protected IncidentService $incidentService
    ) {}

    public function isGoogleApiConfigured(): bool
    {
        return filled(config('services.google_cse.api_key'))
            && filled(config('services.google_cse.cx'));
    }

    public function checkAll(): int
    {
        $websites = Website::query()->active()->orderBy('id')->get();
        foreach ($websites as $website) {
            $this->checkWebsite($website);
        }

        return $websites->count();
    }

    /**
     * Run technical SEO & Live Google Indexing check on a website target.
     */
    public function checkWebsite(Website $website): Website
    {
        $targetDisplay = parse_url($website->url, PHP_URL_HOST) ?: $website->name;
        $startNs = hrtime(true);

        $issues = [];
        $httpStatus = null;
        $metaRobots = null;
        $canonicalUrl = null;
        $canonicalStatus = 'missing';
        $robotsAllowed = true;
        $hasNoindex = false;

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'ArdataMonitor/1.0 (+PT Ardata Media SEO Probe)',
                    'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
                ])
                ->get($website->url);

            $httpStatus = $response->status();
            if ($httpStatus !== 200) {
                $issues[] = sprintf('Status HTTP bukan 200 OK (diterima HTTP %d).', $httpStatus);
            }

            $xRobots = trim((string) $response->header('X-Robots-Tag'));
            if ($xRobots !== '') {
                $metaRobots = 'X-Robots-Tag: '.$xRobots;
                $xLower = strtolower($xRobots);
                if (str_contains($xLower, 'noindex') || preg_match('/\bnone\b/', $xLower) === 1) {
                    $hasNoindex = true;
                    $issues[] = 'Header HTTP X-Robots-Tag mengandung noindex/none ('.$xRobots.').';
                }
            }

            $html = (string) $response->body();
            if ($html !== '') {
                // Parse <meta name="robots|googlebot">
                if (preg_match_all('/<meta\b[^>]*>/i', $html, $metaMatches)) {
                    foreach ($metaMatches[0] as $metaTag) {
                        if (preg_match('/name\s*=\s*["\']?(robots|googlebot)["\']?/i', $metaTag) === 1
                            && preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $metaTag, $contentMatch) === 1) {
                            $metaContent = trim($contentMatch[1]);
                            $metaRobots = $metaRobots ? $metaRobots.' | '.$metaContent : $metaContent;
                            $contentLower = strtolower($metaContent);
                            if (str_contains($contentLower, 'noindex') || preg_match('/\bnone\b/', $contentLower) === 1) {
                                $hasNoindex = true;
                                $issues[] = 'Tag <meta name="robots"> mengandung noindex/none ('.$metaContent.').';
                            }
                            break;
                        }
                    }
                }

                // Parse <link rel="canonical" href="...">
                if (preg_match_all('/<link\b[^>]*>/i', $html, $linkMatches)) {
                    foreach ($linkMatches[0] as $linkTag) {
                        if (preg_match('/rel\s*=\s*["\']?canonical["\']?/i', $linkTag) === 1
                            && preg_match('/href\s*=\s*["\']([^"\']+)["\']/i', $linkTag, $hrefMatch) === 1) {
                            $canonicalUrl = trim($hrefMatch[1]);
                            $canonicalStatus = $this->evaluateCanonical($website->url, $canonicalUrl);
                            if ($canonicalStatus === 'mismatch') {
                                $issues[] = sprintf('Tag canonical mengarah ke URL/domain berbeda (%s).', $canonicalUrl);
                            }
                            break;
                        }
                    }
                }
            }

            // Check robots.txt
            $robotsAllowed = $this->checkRobotsTxt($website->url);
            if (! $robotsAllowed) {
                $issues[] = 'File robots.txt memblokir seluruh indexing (Disallow: /).';
            }
        } catch (Throwable $e) {
            $issues[] = 'Gagal mengakses halaman untuk audit SEO: '.mb_substr($e->getMessage(), 0, 160);
        }

        // Check Live Indexing via Google Custom Search API (if configured)
        $googleIndexStatus = $this->checkGoogleLiveIndex($website->url);
        $googleIndexedAt = $website->google_indexed_at;
        $wasPreviouslyIndexed = $website->google_index_status === 'indexed';

        if ($googleIndexStatus === 'indexed') {
            $googleIndexedAt = now();
        } elseif ($googleIndexStatus === 'deindexed') {
            $issues[] = $wasPreviouslyIndexed
                ? 'URL terdeteksi tiba-tiba DE-INDEX (hilang dari indeks Google)!'
                : 'URL tidak ditemukan di indeks pencarian Google (de-indexed / belum terindeks).';
        }

        $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        $aiService = new AiDiagnosisService;
        $aiSeoResult = $aiService->analyzeSeoCheck($website->url, [
            'http_status' => $httpStatus,
            'meta_robots' => $metaRobots ?? 'index, follow',
            'canonical_url' => $canonicalUrl,
            'canonical_status' => $canonicalStatus,
            'robots_txt_allowed' => $robotsAllowed,
            'google_index_status' => $googleIndexStatus,
            'detected_issues' => $issues,
        ]);

        if ($aiSeoResult !== null && ! empty($aiSeoResult['issues'])) {
            foreach ($aiSeoResult['issues'] as $aiIssue) {
                if (! in_array($aiIssue, $issues, true)) {
                    $issues[] = '['.$aiService->activeProviderLabel().'] '.$aiIssue;
                }
            }
        }

        $updateData = [
            'canonical_url' => $canonicalUrl,
            'canonical_status' => $canonicalStatus,
            'robots_txt_allowed' => $robotsAllowed,
            'meta_robots' => $metaRobots ?? 'index, follow',
            'google_index_status' => $googleIndexStatus,
            'google_indexed_at' => $googleIndexedAt,
            'seo_checked_at' => now(),
            'seo_issues' => $issues,
        ];

        if ($httpStatus !== null) {
            $updateData['http_status'] = $httpStatus;
        }

        if ($website->check_category === 'live_and_indexing') {
            $updateData['login_status'] = ($hasNoindex || ! $robotsAllowed || $googleIndexStatus === 'deindexed')
                ? 'failed'
                : 'success';
        }

        $website->update($updateData);

        $isSeoHealthy = ! $hasNoindex && $robotsAllowed && $googleIndexStatus !== 'deindexed' && ($httpStatus === null || $httpStatus === 200);
        $defaultSeoSummary = $isSeoHealthy
            ? 'SEO & Indexing normal (Canonical: '.$canonicalStatus.', Robots: OK)'
            : implode(' ', array_slice($issues, 0, 2));
        $seoSummary = ($aiSeoResult !== null && $aiSeoResult['summary'] !== '')
            ? '['.$aiService->activeProviderLabel().'] '.$aiSeoResult['summary']
            : $defaultSeoSummary;

        MonitoringLog::query()->create([
            'target_type' => 'website',
            'target_id' => $website->id,
            'target_name' => $targetDisplay,
            'check_category' => 'seo_indexing',
            'status' => $isSeoHealthy ? 'indexed' : ($googleIndexStatus === 'deindexed' ? 'deindexed' : 'indexing_blocked'),
            'is_healthy' => $isSeoHealthy,
            'http_status' => $httpStatus,
            'response_time_ms' => $elapsedMs,
            'summary' => $seoSummary,
            'details' => [
                'url' => $website->url,
                'canonical_url' => $canonicalUrl,
                'canonical_status' => $canonicalStatus,
                'robots_txt_allowed' => $robotsAllowed,
                'meta_robots' => $metaRobots,
                'google_index_status' => $googleIndexStatus,
                'engine' => $aiService->isConfigured() ? $aiService->activeProviderLabel() : 'Standard Probe',
            ],
            'checked_at' => now(),
        ]);

        // Trigger incident & Fonnte WA Alert if de-indexed or blocked
        if ($googleIndexStatus === 'deindexed') {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                'category' => 'seo_deindexed',
                'http_code' => 'DE-INDEX',
                'response_time_ms' => $elapsedMs,
                'initial_url' => $website->url,
                'technical_log' => implode("\n", array_merge(
                    ['Target: '.$website->url, 'Status Live Google Indexing: DE-INDEXED'],
                    array_map(fn (string $issue): string => '- '.$issue, $issues)
                )),
            ]);
        } elseif ($hasNoindex || ! $robotsAllowed) {
            $this->incidentService->recordOrUpdateIncident('website', $website->id, $targetDisplay, [
                'category' => 'indexing_blocked',
                'http_code' => 'NOINDEX',
                'response_time_ms' => $elapsedMs,
                'initial_url' => $website->url,
                'technical_log' => implode("\n", array_merge(
                    ['Target: '.$website->url, 'Pemeriksaan SEO & Indexing mendeteksi pemblokiran:'],
                    array_map(fn (string $issue): string => '- '.$issue, $issues)
                )),
            ]);
        } else {
            $this->incidentService->resolveTargetIncidents(
                'website',
                $website->id,
                $targetDisplay,
                'SEO & Indexing kembali normal',
                ['indexing_blocked', 'seo_deindexed']
            );
        }

        return $website->fresh();
    }

    protected function evaluateCanonical(string $targetUrl, string $canonicalUrl): string
    {
        $targetHost = $this->normalizeHost($targetUrl);
        $canonicalHost = $this->normalizeHost($canonicalUrl);

        if ($canonicalHost === '') {
            // Relative canonical URL on same host
            return 'valid';
        }

        return $targetHost === $canonicalHost ? 'valid' : 'mismatch';
    }

    protected function normalizeHost(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    protected function checkRobotsTxt(string $url): bool
    {
        $parsedUrl = parse_url($url);
        if (empty($parsedUrl['scheme']) || empty($parsedUrl['host'])) {
            return true;
        }

        $port = isset($parsedUrl['port']) ? ':'.$parsedUrl['port'] : '';
        $robotsUrl = $parsedUrl['scheme'].'://'.$parsedUrl['host'].$port.'/robots.txt';

        try {
            $robotsResponse = Http::timeout(5)
                ->connectTimeout(3)
                ->withoutVerifying()
                ->get($robotsUrl);

            if (! $robotsResponse->successful()) {
                return true;
            }

            $inGlobalAgent = false;
            foreach (preg_split('/\r\n|\r|\n/', (string) $robotsResponse->body()) ?: [] as $line) {
                $clean = trim(preg_replace('/#.*$/', '', $line) ?? '');
                if ($clean === '') {
                    continue;
                }
                if (preg_match('/^user-agent\s*:\s*(.+)$/i', $clean, $uaMatch) === 1) {
                    $ua = strtolower(trim($uaMatch[1]));
                    $inGlobalAgent = ($ua === '*' || str_contains($ua, 'googlebot'));

                    continue;
                }
                if ($inGlobalAgent && preg_match('/^disallow\s*:\s*\/\s*$/i', $clean) === 1) {
                    return false;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return true;
    }

    protected function checkGoogleLiveIndex(string $url): string
    {
        if (! $this->isGoogleApiConfigured()) {
            return 'unconfigured';
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return 'error';
        }

        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $query = $path !== '' ? 'site:'.$host.'/'.$path : 'site:'.$host;

        try {
            $response = Http::timeout(8)
                ->connectTimeout(4)
                ->get((string) config('services.google_cse.endpoint'), [
                    'key' => (string) config('services.google_cse.api_key'),
                    'cx' => (string) config('services.google_cse.cx'),
                    'q' => $query,
                    'num' => 1,
                ]);

            if (! $response->successful()) {
                return 'error';
            }

            $json = $response->json();
            $totalResults = (int) ($json['searchInformation']['totalResults'] ?? 0);
            $items = is_array($json['items'] ?? null) ? $json['items'] : [];

            return ($totalResults > 0 || count($items) > 0) ? 'indexed' : 'deindexed';
        } catch (Throwable) {
            return 'error';
        }
    }
}
