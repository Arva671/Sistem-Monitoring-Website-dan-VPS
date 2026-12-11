<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SeoProperty extends Model
{
    public const DAILY_GSC_QUOTA_LIMIT = 2000;

    protected $fillable = [
        'website_id',
        'name',
        'base_url',
        'gsc_site_url',
        'sitemap_url',
        'sitemap_urls',
        'preferred_method',
        'gsc_service_account_json',
        'is_active',
        'monitor_cwv',
        'check_interval_minutes',
        'daily_gsc_quota_used',
        'quota_reset_date',
        'robots_txt_hash',
        'robots_txt_snapshot',
        'robots_checked_at',
        'last_synced_at',
        'last_gsc_synced_at',
        'last_cwv_checked_at',
    ];

    protected $hidden = [
        'gsc_service_account_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'website_id' => 'integer',
            'sitemap_urls' => 'array',
            'gsc_service_account_json' => SafeEncryptedString::class,
            'is_active' => 'boolean',
            'monitor_cwv' => 'boolean',
            'check_interval_minutes' => 'integer',
            'daily_gsc_quota_used' => 'integer',
            'quota_reset_date' => 'date',
            'robots_txt_snapshot' => 'array',
            'robots_checked_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_gsc_synced_at' => 'datetime',
            'last_cwv_checked_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class, 'website_id');
    }

    public function urls(): HasMany
    {
        return $this->hasMany(SeoUrl::class, 'seo_property_id');
    }

    public function gscDailyMetrics(): HasMany
    {
        return $this->hasMany(SeoGscDailyMetric::class, 'seo_property_id');
    }

    public function cwvChecks(): HasMany
    {
        return $this->hasMany(SeoCwvCheck::class, 'seo_property_id');
    }

    public function resolvedGscServiceAccountJson(): ?string
    {
        $perProperty = trim((string) $this->gsc_service_account_json);
        if ($perProperty !== '') {
            return $perProperty;
        }

        return SeoSetting::current()->resolvedJson();
    }

    public function resolvedGscSiteUrl(): ?string
    {
        $explicit = trim((string) $this->gsc_site_url);
        if ($explicit !== '') {
            return $explicit;
        }

        return self::deriveDefaultGscSiteUrl((string) ($this->base_url ?: $this->website?->url));
    }

    public static function deriveDefaultGscSiteUrl(string $url): ?string
    {
        $host = strtolower((string) (parse_url(trim($url), PHP_URL_HOST) ?: ''));
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        return $host !== '' ? 'sc-domain:'.$host : null;
    }

    public function hasGscCredentials(): bool
    {
        return ! empty($this->resolvedGscServiceAccountJson()) && ! empty($this->resolvedGscSiteUrl());
    }

    /**
     * @return array<int, string>
     */
    public function extractedSitemapUrls(): array
    {
        $list = is_array($this->sitemap_urls) ? $this->sitemap_urls : [];
        if (! empty($this->sitemap_url)) {
            array_unshift($list, trim((string) $this->sitemap_url));
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $u): string => trim((string) $u),
            $list
        ))));
    }

    public function remainingDailyGscQuota(): int
    {
        $today = now()->timezone('UTC')->toDateString();
        $resetDate = $this->quota_reset_date?->toDateString();

        $used = $resetDate === $today ? (int) $this->daily_gsc_quota_used : 0;

        return max(0, self::DAILY_GSC_QUOTA_LIMIT - $used);
    }

    public function isDueForCheck(?Carbon $now = null): bool
    {
        if ($this->is_active === false) {
            return false;
        }

        $latestCheckedAt = $this->urls()->max('last_checked_at');
        if ($latestCheckedAt === null) {
            return $this->urls()->exists();
        }

        $interval = max(1, (int) ($this->check_interval_minutes ?? 1440));
        $reference = $now ?? now();

        return Carbon::parse($latestCheckedAt)->addMinutes($interval)->lte($reference);
    }
}
