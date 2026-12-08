<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErrorLog extends Model
{
    protected $fillable = [
        'target_type',
        'target_id',
        'target_name',
        'category',
        'fingerprint',
        'http_code',
        'response_time_ms',
        'initial_url',
        'redirect_url',
        'technical_log',
        'ai_summary',
        'ai_analyzed_at',
        'wa_sent',
        'status',
        'occurrence_count',
        'occurred_at',
        'last_occurred_at',
        'resolved_at',
        'resolution_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'response_time_ms' => 'integer',
            'wa_sent' => 'boolean',
            'occurrence_count' => 'integer',
            'occurred_at' => 'datetime',
            'last_occurred_at' => 'datetime',
            'resolved_at' => 'datetime',
            'ai_analyzed_at' => 'datetime',
        ];
    }

    public function alertHistories(): HasMany
    {
        return $this->hasMany(AlertHistory::class, 'error_log_id');
    }

    public static function makeFingerprint(string $targetType, int $targetId, string $category): string
    {
        return hash('sha256', sprintf('%s:%d:%s', $targetType, $targetId, $category));
    }
}
