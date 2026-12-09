<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoIndexCheck extends Model
{
    protected $fillable = [
        'seo_url_id',
        'method_used',
        'index_status',
        'http_status',
        'is_indexable',
        'robots_allowed',
        'has_noindex',
        'canonical_matches',
        'canonical_status',
        'coverage_state',
        'diagnosis_summary',
        'recommended_action',
        'raw_meta',
        'checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seo_url_id' => 'integer',
            'http_status' => 'integer',
            'is_indexable' => 'boolean',
            'robots_allowed' => 'boolean',
            'has_noindex' => 'boolean',
            'canonical_matches' => 'boolean',
            'raw_meta' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function seoUrl(): BelongsTo
    {
        return $this->belongsTo(SeoUrl::class, 'seo_url_id');
    }
}
