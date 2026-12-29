<?php

namespace App\Services;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Support\MonitorHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Throwable;

class InternalArticleService
{
    public const API_URL = 'https://internal.ardata.co.id/api/publish-articles';

    /**
     * Fetch published/scheduled articles from Ardata Internal System.
     *
     * @return array{ok: bool, articles: array<int, array<string, mixed>>, error: ?string}
     */
    public function fetchArticles(?string $date = null, ?string $status = null, int $days = 7): array
    {
        try {
            $response = MonitorHttp::json(20, 10)
                ->retry(
                    [500, 1200],
                    static fn (Throwable $e): bool => $e instanceof ConnectionException
                        || ($e instanceof RequestException && $e->response->serverError()),
                    throw: false
                )
                ->get(self::API_URL);

            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'articles' => [],
                    'error' => 'Gagal mengambil data dari internal.ardata.co.id (HTTP '.$response->status().').',
                ];
            }

            $payload = $response->json();
            if (! is_array($payload) || empty($payload['success']) || ! is_array($payload['data'] ?? null)) {
                return [
                    'ok' => false,
                    'articles' => [],
                    'error' => 'Format respons API internal.ardata.co.id tidak sesuai.',
                ];
            }

            $cutoff = now()->timezone('Asia/Jakarta')->subDays(max(0, $days - 1))->toDateString();
            $articles = [];

            foreach ($payload['data'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $articleDate = trim((string) ($row['articleDate'] ?? ''));
                if ($date !== null && $date !== '') {
                    if ($articleDate !== $date) {
                        continue;
                    }
                } elseif ($articleDate !== '' && $articleDate < $cutoff) {
                    continue;
                }

                $resultStatus = strtoupper(trim((string) ($row['resultStatus'] ?? 'PENDING')));
                if ($status !== null && $status !== '' && $resultStatus !== strtoupper($status)) {
                    continue;
                }

                $resultUrl = isset($row['resultUrl']) && is_string($row['resultUrl']) && trim($row['resultUrl']) !== ''
                    ? trim($row['resultUrl'])
                    : null;

                $articles[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'article_date' => $articleDate,
                    'pic_name' => trim((string) ($row['picName'] ?? '-')),
                    'topic' => trim((string) ($row['topic'] ?? '-')),
                    'post_at' => trim((string) ($row['postAt'] ?? '-')),
                    'result_status' => $resultStatus,
                    'result_url' => $resultUrl,
                    'updated_at' => $row['updatedAt'] ?? null,
                ];
            }

            usort($articles, static function (array $a, array $b): int {
                $dateCmp = strcmp($b['article_date'], $a['article_date']);
                if ($dateCmp !== 0) {
                    return $dateCmp;
                }

                $aDone = $a['result_status'] === 'SELESAI' ? 0 : 1;
                $bDone = $b['result_status'] === 'SELESAI' ? 0 : 1;
                if ($aDone !== $bDone) {
                    return $aDone <=> $bDone;
                }

                return $b['id'] <=> $a['id'];
            });

            $articles = $this->attachLocalSeoStatus($articles);

            return [
                'ok' => true,
                'articles' => $articles,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'articles' => [],
                'error' => 'Gagal menghubungi internal.ardata.co.id: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Sync finished article URLs into matching SeoProperty seo_urls rows when the target domain exists in Ardata Monitor.
     *
     * @param  array<int, array<string, mixed>>  $articles
     */
    public function syncFinishedUrlsToSeoProperties(array $articles): int
    {
        $websites = Website::query()->with('seoProperty')->get();
        $propertyByHost = [];

        foreach ($websites as $website) {
            $host = strtolower((string) (parse_url($website->url, PHP_URL_HOST) ?: ''));
            $host = preg_replace('/^www\./i', '', $host) ?: $host;
            if ($host !== '' && $website->seoProperty) {
                $propertyByHost[$host] = $website->seoProperty;
            }
        }

        $candidates = [];

        foreach ($articles as $article) {
            if (($article['result_status'] ?? '') !== 'SELESAI' || empty($article['result_url'])) {
                continue;
            }

            $url = (string) $article['result_url'];
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
            $host = preg_replace('/^www\./i', '', $host) ?: $host;

            /** @var SeoProperty|null $property */
            $property = $propertyByHost[$host] ?? null;
            if (! $property) {
                continue;
            }

            $normalized = SeoUrl::normalizeStoredUrl($url);
            $hash = SeoUrl::makeUrlHash($normalized);
            $dedupeKey = $property->id.':'.$hash;

            $candidates[$dedupeKey] = [
                'seo_property_id' => $property->id,
                'url_hash' => $hash,
                'url' => $normalized,
            ];
        }

        if ($candidates === []) {
            return 0;
        }

        $hashes = array_values(array_unique(array_column($candidates, 'url_hash')));
        $propertyIds = array_values(array_unique(array_column($candidates, 'seo_property_id')));

        $existingKeys = SeoUrl::query()
            ->whereIn('seo_property_id', $propertyIds)
            ->whereIn('url_hash', $hashes)
            ->get(['seo_property_id', 'url_hash'])
            ->mapWithKeys(static fn (SeoUrl $row): array => [($row->seo_property_id.':'.$row->url_hash) => true])
            ->all();

        $now = now();
        $rowsToInsert = [];

        foreach ($candidates as $key => $candidate) {
            if (isset($existingKeys[$key])) {
                continue;
            }

            $rowsToInsert[] = [
                'seo_property_id' => $candidate['seo_property_id'],
                'url' => $candidate['url'],
                'url_hash' => $candidate['url_hash'],
                'source' => 'manual',
                'index_status' => 'pending',
                'is_indexable' => true,
                'in_sitemap' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rowsToInsert === []) {
            return 0;
        }

        return SeoUrl::query()->insertOrIgnore($rowsToInsert);
    }

    /**
     * Attach local SeoUrl index status if the article URL is already tracked in Ardata Monitor.
     *
     * @param  array<int, array<string, mixed>>  $articles
     * @return array<int, array<string, mixed>>
     */
    protected function attachLocalSeoStatus(array $articles): array
    {
        $hashes = [];
        foreach ($articles as $article) {
            if (! empty($article['result_url'])) {
                $normalized = SeoUrl::normalizeStoredUrl((string) $article['result_url']);
                $hashes[] = SeoUrl::makeUrlHash($normalized);
            }
        }

        /** @var Collection<string, SeoUrl> $seoByHash */
        $seoByHash = $hashes !== []
            ? SeoUrl::query()->whereIn('url_hash', array_values(array_unique($hashes)))->get()->keyBy('url_hash')
            : collect();

        foreach ($articles as &$article) {
            $article['index_status'] = null;
            $article['index_reason'] = null;
            if (! empty($article['result_url'])) {
                $normalized = SeoUrl::normalizeStoredUrl((string) $article['result_url']);
                $hash = SeoUrl::makeUrlHash($normalized);
                $seoUrl = $seoByHash->get($hash);
                if ($seoUrl) {
                    $article['index_status'] = $seoUrl->index_status;
                    $article['index_reason'] = $seoUrl->blocking_reason ?: $seoUrl->coverage_state;
                }
            }
        }
        unset($article);

        return $articles;
    }
}
