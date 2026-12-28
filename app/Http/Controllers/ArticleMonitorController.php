<?php

namespace App\Http\Controllers;

use App\Services\FonnteService;
use App\Services\InternalArticleService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ArticleMonitorController extends Controller
{
    public function __construct(
        protected InternalArticleService $articleService,
        protected FonnteService $fonnteService
    ) {}

    public function index(Request $request): View
    {
        $today = now()->timezone('Asia/Jakarta')->toDateString();
        $date = trim($request->string('date')->toString());
        $status = trim($request->string('status')->toString());
        $search = mb_strtolower(trim($request->string('search')->toString()));

        if ($date === '' && ! $request->has('date')) {
            $date = $today;
        }

        $result = $this->articleService->fetchArticles(
            $date !== '' ? $date : null,
            $status !== '' ? $status : null,
            7
        );

        $articles = $result['articles'];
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
        ];

        $filters = [
            'date' => $date,
            'status' => $status,
            'search' => $request->string('search')->toString(),
        ];

        return view('articles.index', [
            'articles' => $articles,
            'summary' => $summary,
            'filters' => $filters,
            'fetchError' => $result['error'],
            'today' => $today,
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
}
