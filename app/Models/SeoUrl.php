<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SeoUrl extends Model
{
    protected $fillable = [
        'seo_property_id',
        'url',
        'url_hash',
        'source',
        'index_status',
        'last_verdict',
        'coverage_state',
        'http_status',
        'is_indexable',
        'blocking_reason',
        'canonical_url',
        'http_canonical_url',
        'header_robots',
        'meta_title',
        'title_length',
        'meta_description',
        'description_length',
        'redirect_chain',
        'in_sitemap',
        'sitemap_lastmod',
        'sitemap_priority',
        'is_removed_from_sitemap',
        'first_indexed_at',
        'last_crawl_time',
        'last_checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seo_property_id' => 'integer',
            'http_status' => 'integer',
            'is_indexable' => 'boolean',
            'title_length' => 'integer',
            'description_length' => 'integer',
            'redirect_chain' => 'array',
            'in_sitemap' => 'boolean',
            'is_removed_from_sitemap' => 'boolean',
            'first_indexed_at' => 'datetime',
            'last_crawl_time' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(SeoProperty::class, 'seo_property_id');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(SeoIndexCheck::class, 'seo_url_id');
    }

    public function latestCheck(): HasOne
    {
        return $this->hasOne(SeoIndexCheck::class, 'seo_url_id')
            ->latestOfMany('checked_at');
    }

    public static function makeUrlHash(string $url): string
    {
        return hash('sha256', self::normalizeStoredUrl($url));
    }

    public static function normalizeStoredUrl(string $url): string
    {
        $trimmed = trim($url);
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
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$portSuffix.$path.$query;
    }
}
