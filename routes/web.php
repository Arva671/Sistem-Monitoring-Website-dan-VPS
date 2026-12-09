<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ErrorLogController;
use App\Http\Controllers\NotificationHistoryController;
use App\Http\Controllers\SeoIndexingController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\VpsController;
use App\Http\Controllers\WebsiteController;
use App\Http\Controllers\WhatsappSettingController;
use Illuminate\Support\Facades\Route;

// Dashboard Overview
Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::post('/dashboard/correlate', [DashboardController::class, 'correlate'])->name('dashboard.correlate');
Route::get('/monitoring/status', [DashboardController::class, 'status'])->name('monitoring.status');

// Manajemen Website
Route::get('/websites', [WebsiteController::class, 'index'])->name('websites.index');
Route::post('/websites', [WebsiteController::class, 'store'])->name('websites.store');
Route::post('/websites/check-all', [WebsiteController::class, 'checkAll'])->name('websites.check-all');
Route::put('/websites/{website}', [WebsiteController::class, 'update'])->whereNumber('website')->name('websites.update');
Route::delete('/websites/{website}', [WebsiteController::class, 'destroy'])->whereNumber('website')->name('websites.destroy');
Route::post('/websites/{website}/check', [WebsiteController::class, 'check'])->whereNumber('website')->name('websites.check');
Route::post('/websites/{website}/check-defacement', [WebsiteController::class, 'checkDefacement'])->whereNumber('website')->name('websites.check-defacement');
Route::patch('/websites/{website}/maintenance', [WebsiteController::class, 'toggleMaintenance'])->whereNumber('website')->name('websites.maintenance');

// SEO & Live Indexing Check
Route::get('/seo', fn () => redirect()->route('seo.index'));
Route::get('/seo-indexing', [SeoIndexingController::class, 'index'])->name('seo.index');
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

// Autentikasi & Manajemen Akun
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
Route::patch('/users/{user}/role', [UserManagementController::class, 'updateRole'])->whereNumber('user')->name('users.role');
Route::patch('/users/{user}/password', [UserManagementController::class, 'updatePassword'])->whereNumber('user')->name('users.password');
Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->whereNumber('user')->name('users.destroy');

// Cron Production (Terproteksi CRON_SECRET)
Route::get('/cron/monitor', [CronController::class, 'monitor'])->name('cron.monitor');
Route::get('/cron/seo', [CronController::class, 'seo'])->name('cron.seo');
Route::get('/cron/recap', [CronController::class, 'recap'])->name('cron.recap');
Route::get('/cron/prune', [CronController::class, 'prune'])->name('cron.prune');
