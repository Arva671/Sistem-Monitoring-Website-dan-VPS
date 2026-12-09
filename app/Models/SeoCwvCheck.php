<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoCwvCheck extends Model
{
    protected $fillable = [
        'seo_property_id',
        'strategy',
        'target_url',
        'performance_score',
        'lcp_ms',
        'inp_ms',
        'cls_score',
        'fcp_ms',
        'ttfb_ms',
        'data_source',
        'overall_status',
        'raw_metrics',
        'checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seo_property_id' => 'integer',
            'performance_score' => 'integer',
            'lcp_ms' => 'float',
            'inp_ms' => 'float',
            'cls_score' => 'float',
            'fcp_ms' => 'float',
            'ttfb_ms' => 'float',
            'raw_metrics' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(SeoProperty::class, 'seo_property_id');
    }
}
