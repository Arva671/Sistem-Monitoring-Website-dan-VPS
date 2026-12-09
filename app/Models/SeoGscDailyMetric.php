<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoGscDailyMetric extends Model
{
    protected $fillable = [
        'seo_property_id',
        'metric_date',
        'clicks',
        'impressions',
        'ctr',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seo_property_id' => 'integer',
            'metric_date' => 'date',
            'clicks' => 'integer',
            'impressions' => 'integer',
            'ctr' => 'float',
            'position' => 'float',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(SeoProperty::class, 'seo_property_id');
    }
}
