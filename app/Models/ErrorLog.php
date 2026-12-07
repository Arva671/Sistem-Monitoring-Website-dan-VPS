<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErrorLog extends Model
{
    protected $fillable = [
        'target_type',
        'target_id',
        'target_name',
        'category',
        'http_code',
        'response_time_ms',
        'initial_url',
        'redirect_url',
        'technical_log',
        'wa_sent',
        'status',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'response_time_ms' => 'integer',
            'wa_sent' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }
}
