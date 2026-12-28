<?php

namespace App\Http\Controllers;

use App\Models\SeoProperty;
use App\Models\SeoUrl;
use App\Models\Website;
use App\Services\FonnteService;
use App\Services\InternalArticleService;
use App\Services\SeoIndexingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ArticleMonitorController extends Controller
{
    public function __construct(
        protected InternalArticleService $articleService,
        protected FonnteService $fonnteService,
        protected SeoIndexingService $seoIndexingService
    ) {}

    public function index(Request $request): View
    {
        $today = now()->timezone('Asia/Jakarta')->toDateString();
        $twoDaysAgo = now()->timezone('Asia/Jakarta')->subDays(2)->toDateString();
        $dueIndex = $request->boolean('due_index');
        $date = trim($request->string('date')->toString());
        $status = trim($request->string('status')->toString());
        $search = mb_strtolower(trim($request->string('search')->toString()));

        if ($dueIndex) {
            $date = '';
            $status = 'SELESAI';
            $result = $this->articleService->fetchArticles(null, 'SELESAI', 14);
        } else {
            if ($date === '' && ! $request->has('date')) {
                $date = $today;
            }

            $result = $this->articleService->fetchArticles(
                $date !== '' ? $date : null,
                $status !== '' ? $status : null,
                7
            );
        }

        $articles = array_map(static function (array $item) use ($twoDaysAgo): array {
            $articleDate = trim((string) ($item['article_date'] ?? ''));
            $isPublished = ($item['result_status'] ?? '') === 'SELESAI' && ! empty($item['result_url']);
            $isOlderThanTwoDays = $articleDate !== '' && $articleDate <= $twoDaysAgo;
            $isNotIndexed = ($item['index_status'] ?? null) !== 'indexed';

            $item['is_due_index'] = $isPublished && $isOlderThanTwoDays && $isNotIndexed;

            return $item;
        }, $result['articles']);

        if ($dueIndex) {
            $articles = array_values(array_filter(
                $articles,
                static fn (array $item): bool => (bool) ($item['is_due_index'] ?? false)
            ));
        }

        if ($search !== '') {
            $articles = array_values(array_filter($articles, static function (array $item) use ($search): bool {
                $haystack = mb_strtolower(
                    ($item['topic'] ?? '').' '.($item['post_at'] ?? '').' '.($item['pic_name'] ?? '').' '.($item['result_url'] ?? '')
                );

                return str_contains($haystack, $search);
            }));
        }

        $summary = [
            'total' => count($articles),
            'selesai' => count(array_filter($articles, static fn (array $a): bool => ($a['result_status'] ?? '') === 'SELESAI')),
            'pending' => count(array_filter($articles, static fn (array $a): bool => ($a['result_status'] ?? '') !== 'SELESAI')),
            'due_index' => count(array_filter($articles, static fn (array $a): bool => (bool) ($a['is_due_index'] ?? false))),
        ];

        $filters = [
            'date' => $date,
            'status' => $status,
            'search' => $request->string('search')->toString(),
            'due_index' => $dueIndex,
        ];

        return view('articles.index', [
            'articles' => $articles,
            'summary' => $summary,
            'filters' => $filters,
            'fetchError' => $result['error'],
            'today' => $today,
            'twoDaysAgo' => $twoDaysAgo,
        ]);
    }

    public function syncToSeo(Request $request): RedirectResponse
    {
        $date = trim($request->string('date')->toString()) ?: now()->timezone('Asia/Jakarta')->toDateString();
        $result = $this->articleService->fetchArticles($date, 'SELESAI', 7);

        if (! $result['ok']) {
            return back()->with('error', $result['error'] ?: 'Gagal mengambil artikel dari internal.ardata.co.id.');
        }

        $added = $this->articleService->syncFinishedUrlsToSeoProperties($result['articles']);

        return back()->with(
            'success',
            sprintf('Sinkronisasi selesai: %d URL artikel baru dimasukkan ke daftar cek index Ardata Monitor.', $added)
        );
    }

    public function sendWhatsappRecap(Request $request): RedirectResponse
    {
        $date = trim($request->string('date')->toString()) ?: now()->timezone('Asia/Jakarta')->toDateString();
        $result = $this->fonnteService->sendDailyArticlesRecap($date);

        if (! $result['ok']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }

    public function checkIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'url', 'max:2048'],
        ]);

        $normalizedUrl = SeoUrl::normalizeStoredUrl($validated['url']);
        $urlHash = SeoUrl::makeUrlHash($normalizedUrl);
        $seoUrl = SeoUrl::query()->where('url_hash', $urlHash)->first();

        if (! $seoUrl) {
            $host = strtolower(preg_replace('/^www\./i', '', (string) parse_url($normalizedUrl, PHP_URL_HOST)));
            $website = Website::query()->get()->first(static function (Website $w) use ($host): bool {
                $wHost = strtolower(preg_replace('/^www\./i', '', (string) parse_url((string) $w->url, PHP_URL_HOST)));

                return $wHost !== '' && $wHost === $host;
            });

            if ($website) {
                $property = SeoProperty::query()->firstOrCreate(
                    ['website_id' => $website->id],
                    [
                        'gsc_site_url' => $website->url,
                        'preferred_method' => 'auto',
                        'is_active' => true,
                    ]
                );

                $seoUrl = SeoUrl::query()->firstOrCreate(
                    ['seo_property_id' => $property->id, 'url_hash' => $urlHash],
                    [
                        'url' => $normalizedUrl,
                        'source' => 'internal_article',
                        'index_status' => 'pending',
                        'is_indexable' => true,
                    ]
                );
            }
        }

        if ($seoUrl) {
            $check = $this->seoIndexingService->checkUrl($seoUrl);
            $fresh = $seoUrl->fresh();
            $status = (string) ($fresh?->index_status ?? $check->index_status ?? 'pending');
            $reason = $fresh?->blocking_reason ?: ($fresh?->coverage_state ?: $check->coverage_state);
        } else {
            $audit = $this->seoIndexingService->inspectTechnicalAudit($normalizedUrl);
            $blockingReasons = is_array($audit['blocking_reasons'] ?? null) ? $audit['blocking_reasons'] : [];
            if ($blockingReasons !== []) {
                $status = 'blocked_technical';
                $reason = implode('; ', $blockingReasons);
            } else {
                $status = 'indexable';
                $reason = sprintf('HTTP %s • Teknis SEO OK (website belum terdaftar di Manajemen Website untuk cek GSC)', $audit['http_status'] ?? 200);
            }
        }

        return response()->json([
            'ok' => true,
            'status' => $status,
            'reason' => $reason ?: 'Pengecekan selesai.',
        ]);
    }
}
