<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertHistory extends Model
{
    protected $fillable = [
        'error_log_id',
        'target_type',
        'target_id',
        'target_name',
        'alert_type',
        'channel',
        'recipient',
        'message',
        'is_success',
        'http_status',
        'provider_response',
        'error_message',
        'sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'error_log_id' => 'integer',
            'target_id' => 'integer',
            'is_success' => 'boolean',
            'http_status' => 'integer',
            'provider_response' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function errorLog(): BelongsTo
    {
        return $this->belongsTo(ErrorLog::class, 'error_log_id');
    }
}
