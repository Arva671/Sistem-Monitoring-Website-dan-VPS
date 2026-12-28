<?php

use App\Http\Controllers\ArticleMonitorController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ErrorLogController;
use App\Http\Controllers\NotificationHistoryController;
use App\Http\Controllers\SeoIndexingController;
use App\Http\Controllers\SeoSettingController;
use App\Http\Controllers\VpsController;
use App\Http\Controllers\WebsiteController;
use App\Http\Controllers\WhatsappSettingController;
use Illuminate\Support\Facades\Route;

// Dashboard Overview
Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::post('/dashboard/correlate', [DashboardController::class, 'correlate'])->name('dashboard.correlate');
Route::get('/monitoring/status', [DashboardController::class, 'status'])->name('monitoring.status');

// Manajemen Website (termasuk Live + Indexing SEO & GSC)
Route::get('/websites', [WebsiteController::class, 'index'])->name('websites.index');
Route::get('/websites/seo-export', [WebsiteController::class, 'exportSeo'])->name('websites.seo-export');
Route::post('/websites', [WebsiteController::class, 'store'])->name('websites.store');
Route::post('/websites/check-all', [WebsiteController::class, 'checkAll'])->name('websites.check-all');
Route::put('/websites/{website}', [WebsiteController::class, 'update'])->whereNumber('website')->name('websites.update');
Route::delete('/websites/{website}', [WebsiteController::class, 'destroy'])->whereNumber('website')->name('websites.destroy');
Route::post('/websites/{website}/check', [WebsiteController::class, 'check'])->whereNumber('website')->name('websites.check');
Route::post('/websites/{website}/check-defacement', [WebsiteController::class, 'checkDefacement'])->whereNumber('website')->name('websites.check-defacement');
Route::patch('/websites/{website}/maintenance', [WebsiteController::class, 'toggleMaintenance'])->whereNumber('website')->name('websites.maintenance');
Route::post('/websites/{website}/test-gsc', [WebsiteController::class, 'testGsc'])->whereNumber('website')->name('websites.test-gsc');
Route::post('/websites/{website}/sync-sitemap', [WebsiteController::class, 'syncSitemap'])->whereNumber('website')->name('websites.sync-sitemap');
Route::post('/websites/{website}/discover-urls', [WebsiteController::class, 'discoverUrls'])->whereNumber('website')->name('websites.discover-urls');
Route::get('/websites/{website}/seo-urls', [WebsiteController::class, 'listSeoUrls'])->whereNumber('website')->name('websites.seo-urls.index');
Route::post('/websites/{website}/sync-gsc-trends', [WebsiteController::class, 'syncGscTrends'])->whereNumber('website')->name('websites.sync-gsc-trends');
Route::post('/websites/{website}/check-cwv', [WebsiteController::class, 'checkCwv'])->whereNumber('website')->name('websites.check-cwv');
Route::post('/websites/{website}/seo-urls', [WebsiteController::class, 'storeSeoUrls'])->whereNumber('website')->name('websites.seo-urls.store');
Route::post('/websites/{website}/check-seo-url/{seoUrl}', [WebsiteController::class, 'checkSeoUrl'])->whereNumber('website')->whereNumber('seoUrl')->name('websites.seo-urls.check');

// Redirect halaman SEO terpisah ke Manajemen Website (kategori Live + Indexing)
Route::get('/seo', fn () => redirect()->route('websites.index', ['category' => 'live_and_indexing']));
Route::get('/seo-indexing', fn () => redirect()->route('websites.index', ['category' => 'live_and_indexing']))->name('seo.index');
Route::get('/seo-indexing/export', [SeoIndexingController::class, 'export'])->name('seo.export');
Route::post('/seo-indexing/properties', [SeoIndexingController::class, 'storeProperty'])->name('seo.properties.store');
Route::put('/seo-indexing/properties/{seoProperty}', [SeoIndexingController::class, 'updateProperty'])->whereNumber('seoProperty')->name('seo.properties.update');
Route::delete('/seo-indexing/properties/{seoProperty}', [SeoIndexingController::class, 'destroyProperty'])->whereNumber('seoProperty')->name('seo.properties.destroy');
Route::post('/seo-indexing/properties/{seoProperty}/test-gsc', [SeoIndexingController::class, 'testPropertyGsc'])->whereNumber('seoProperty')->name('seo.properties.test-gsc');
Route::post('/seo-indexing/properties/{seoProperty}/sync-sitemap', [SeoIndexingController::class, 'syncSitemap'])->whereNumber('seoProperty')->name('seo.properties.sync-sitemap');
Route::post('/seo-indexing/properties/{seoProperty}/check', [SeoIndexingController::class, 'checkProperty'])->whereNumber('seoProperty')->name('seo.properties.check');
Route::post('/seo-indexing/urls', [SeoIndexingController::class, 'storeUrls'])->name('seo.urls.store');
Route::post('/seo-indexing/urls/{seoUrl}/check', [SeoIndexingController::class, 'checkUrl'])->whereNumber('seoUrl')->name('seo.urls.check');
Route::delete('/seo-indexing/urls/{seoUrl}', [SeoIndexingController::class, 'destroyUrl'])->whereNumber('seoUrl')->name('seo.urls.destroy');
Route::post('/seo-indexing/test-serp', [SeoIndexingController::class, 'testSerp'])->name('seo.test-serp');
Route::post('/seo-indexing/check-all', [SeoIndexingController::class, 'checkAll'])->name('seo.check-all');
Route::post('/seo-indexing/{website}/check', [SeoIndexingController::class, 'check'])->whereNumber('website')->name('seo.check');
Route::post('/seo-indexing/{website}/analyze', [SeoIndexingController::class, 'analyze'])->whereNumber('website')->name('seo.analyze');

// Server VPS
Route::get('/vps', [VpsController::class, 'index'])->name('vps.index');
Route::post('/vps', [VpsController::class, 'store'])->name('vps.store');
Route::put('/vps/{vpsServer}', [VpsController::class, 'update'])->whereNumber('vpsServer')->name('vps.update');
Route::delete('/vps/{vpsServer}', [VpsController::class, 'destroy'])->whereNumber('vpsServer')->name('vps.destroy');
Route::post('/vps/{vpsServer}/check', [VpsController::class, 'check'])->whereNumber('vpsServer')->name('vps.check');
Route::patch('/vps/{vpsServer}/maintenance', [VpsController::class, 'toggleMaintenance'])->whereNumber('vpsServer')->name('vps.maintenance');

// Log Error & Debug
Route::get('/logs/export', [ErrorLogController::class, 'export'])->name('logs.export');
Route::get('/logs', [ErrorLogController::class, 'index'])->name('logs.index');
Route::post('/logs/{errorLog}/analyze', [ErrorLogController::class, 'analyze'])->whereNumber('errorLog')->name('logs.analyze');
Route::patch('/logs/{errorLog}/resolve', [ErrorLogController::class, 'resolve'])->whereNumber('errorLog')->name('logs.resolve');

// Riwayat Notifikasi
Route::get('/notifications', [NotificationHistoryController::class, 'index'])->name('notifications.index');

// Integrasi WhatsApp (Fonnte)
Route::get('/whatsapp', [WhatsappSettingController::class, 'index'])->name('whatsapp.index');
Route::put('/whatsapp', [WhatsappSettingController::class, 'update'])->name('whatsapp.update');
Route::post('/whatsapp/test', [WhatsappSettingController::class, 'test'])->name('whatsapp.test');
Route::post('/whatsapp/recap', [WhatsappSettingController::class, 'sendRecap'])->name('whatsapp.recap');

// Integrasi Google Search Console (Default Global JSON)
Route::get('/gsc-settings', [SeoSettingController::class, 'index'])->name('gsc-settings.index');
Route::put('/gsc-settings', [SeoSettingController::class, 'update'])->name('gsc-settings.update');
Route::delete('/gsc-settings', [SeoSettingController::class, 'destroy'])->name('gsc-settings.destroy');

// Monitoring Artikel Terbaru (internal.ardata.co.id)
Route::get('/articles', [ArticleMonitorController::class, 'index'])->name('articles.index');
Route::post('/articles/sync', [ArticleMonitorController::class, 'syncToSeo'])->name('articles.sync');
Route::post('/articles/check-index', [ArticleMonitorController::class, 'checkIndex'])->name('articles.check-index');
Route::post('/articles/recap', [ArticleMonitorController::class, 'sendWhatsappRecap'])->name('articles.recap');

// Cron Production (Terproteksi CRON_SECRET)
Route::get('/cron/monitor', [CronController::class, 'monitor'])->name('cron.monitor');
Route::get('/cron/seo', [CronController::class, 'seo'])->name('cron.seo');
Route::get('/cron/recap', [CronController::class, 'recap'])->name('cron.recap');
Route::get('/cron/articles', [CronController::class, 'articles'])->name('cron.articles');
Route::get('/cron/prune', [CronController::class, 'prune'])->name('cron.prune');

// Built-in Dummy VPS Agent endpoints (bisa diakses langsung dari Vercel & Lokal tanpa terminal php -S)
Route::get('/api/dummy-vps/{scenario}', function (string $scenario) {
    $presets = [
        'penuh' => [
            'cpu_usage' => 78.4,
            'ram_usage' => 84.2,
            'ram_total_gb' => 8,
            'ram_used_gb' => 6.74,
            'ram_free_gb' => 1.26,
            'disk_usage' => 96.0,
            'disk_total_gb' => 50,
            'disk_used_gb' => 48,
            'disk_free_gb' => 2,
            'uptime' => '14 hari 6 jam',
        ],
        'aman' => [
            'cpu_usage' => 24.5,
            'ram_usage' => 35.0,
            'ram_total_gb' => 16,
            'ram_used_gb' => 5.6,
            'ram_free_gb' => 10.4,
            'disk_usage' => 28.0,
            'disk_total_gb' => 100,
            'disk_used_gb' => 28,
            'disk_free_gb' => 72,
            'uptime' => '32 hari 14 jam',
        ],
    ];

    $key = array_key_exists($scenario, $presets) ? $scenario : 'aman';

    return response()->json([
        'ok' => true,
        'scenario' => $key,
        'data' => $presets[$key],
        'timestamp' => now()->toIso8601String(),
    ]);
})->name('dummy-vps.metrics');
