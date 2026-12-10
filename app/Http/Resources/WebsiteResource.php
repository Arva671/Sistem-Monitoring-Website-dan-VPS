<?php

namespace App\Http\Resources;

use App\Models\SeoUrl;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Throwable;

class WebsiteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $seoProp = $this->relationLoaded('seoProperty') ? $this->seoProperty : null;
        $gscClientEmail = null;

        if ($seoProp) {
            $resolvedJson = $seoProp->resolvedGscServiceAccountJson();
            if (! empty($resolvedJson)) {
                try {
                    $parsed = app(GoogleSearchConsoleService::class)->parseServiceAccountJson($resolvedJson);
                    $gscClientEmail = $parsed['client_email'];
                } catch (Throwable) {
                    $gscClientEmail = null;
                }
            }
        }

        $mainSeoUrl = null;
        if ($seoProp && $seoProp->relationLoaded('urls')) {
            $normalizedTarget = SeoUrl::normalizeStoredUrl((string) $this->url);
            $mainSeoUrl = $seoProp->urls->firstWhere('url', $normalizedTarget) ?? $seoProp->urls->first();
        }
        $latestSeoCheck = ($mainSeoUrl && $mainSeoUrl->relationLoaded('latestCheck')) ? $mainSeoUrl->latestCheck : null;

        $robotsSnapshot = $seoProp && is_array($seoProp->robots_txt_snapshot) ? $seoProp->robots_txt_snapshot : null;
        $robotsBots = is_array($robotsSnapshot['bots'] ?? null) ? $robotsSnapshot['bots'] : [];
        $aiBlockedCount = 0;
        foreach ($robotsBots as $botInfo) {
            if (($botInfo['group'] ?? '') === 'ai' && ($botInfo['status'] ?? '') === 'blocked') {
                $aiBlockedCount++;
            }
        }

        $latestMobileCwv = ($seoProp && $seoProp->relationLoaded('cwvChecks'))
            ? $seoProp->cwvChecks->where('strategy', 'mobile')->sortByDesc('checked_at')->first()
            : null;
        $sitemapRemovedCount = ($seoProp && $seoProp->relationLoaded('urls'))
            ? $seoProp->urls->where('is_removed_from_sitemap', true)->count()
            : (int) ($seoProp?->sitemap_removed_count ?? 0);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'domain' => parse_url($this->url, PHP_URL_HOST) ?: $this->url,
            'tech_stack' => $this->tech_stack,
            'check_category' => $this->check_category,
            'login_endpoint_url' => $this->login_endpoint_url,
            'dummy_email' => $this->dummy_email,
            'has_dummy_password' => $this->resource->safeDummyPassword() !== '',
            'check_interval_minutes' => $this->check_interval_minutes,
            'is_active' => (bool) ($this->is_active ?? true),
            'is_maintenance' => (bool) ($this->is_maintenance ?? false),
            'expected_keyword' => $this->expected_keyword,
            'http_status' => $this->http_status,
            'live_status' => $this->live_status,
            'content_status' => $this->content_status ?? 'pending',
            'redirect_target_url' => $this->redirect_target_url,
            'login_status' => $this->login_status,
            'robots_txt_allowed' => $this->robots_txt_allowed,
            'meta_robots' => $this->meta_robots,
            'canonical_url' => $this->canonical_url,
            'canonical_status' => $this->canonical_status ?? 'pending',
            'google_index_status' => $this->google_index_status ?? 'pending',
            'seo_checked_at' => $this->seo_checked_at?->toIso8601String(),
            'seo_issues' => is_array($this->seo_issues) ? $this->seo_issues : [],
            // Safe SEO/GSC property metadata (never leaks private_key)
            'seo_property_id' => $seoProp?->id,
            'gsc_site_url' => $seoProp?->gsc_site_url,
            'sitemap_url' => $seoProp?->sitemap_url,
            'sitemap_urls' => $seoProp ? $seoProp->extractedSitemapUrls() : [],
            'preferred_method' => $seoProp?->preferred_method ?? 'auto',
            'has_gsc_credentials' => $seoProp ? $seoProp->hasGscCredentials() : false,
            'gsc_client_email' => $gscClientEmail,
            'daily_gsc_quota_used' => $seoProp ? (int) $seoProp->daily_gsc_quota_used : 0,
            'remaining_gsc_quota' => $seoProp ? $seoProp->remainingDailyGscQuota() : 2000,
            'seo_urls_count' => $seoProp && $seoProp->relationLoaded('urls')
                ? $seoProp->urls->count()
                : (int) ($seoProp?->urls_count ?? 0),
            'monitor_cwv' => (bool) ($seoProp?->monitor_cwv ?? false),
            'cwv_mobile_score' => $latestMobileCwv?->performance_score,
            'cwv_mobile_status' => $latestMobileCwv?->overall_status,
            'has_llms_txt' => $robotsSnapshot ? (bool) ($robotsSnapshot['has_llms_txt'] ?? false) : null,
            'ai_blocked_count' => $aiBlockedCount,
            'sitemap_removed_count' => $sitemapRemovedCount,
            'seo_method_used' => $latestSeoCheck?->method_used,
            'seo_index_status' => $mainSeoUrl?->index_status ?? $this->google_index_status ?? 'pending',
            'seo_coverage_state' => $mainSeoUrl?->coverage_state,
            'seo_blocking_reason' => $mainSeoUrl?->blocking_reason,
            'response_time_ms' => $this->response_time_ms,
            'ssl_expires_at' => $this->ssl_expires_at?->toIso8601String(),
            'ssl_days_remaining' => $this->ssl_days_remaining !== null ? (int) $this->ssl_days_remaining : null,
            'consecutive_failures' => (int) ($this->consecutive_failures ?? 0),
            'is_problematic' => $this->isProblematic(),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
