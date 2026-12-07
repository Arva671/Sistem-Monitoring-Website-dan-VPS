<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonitoringLog extends Model
{
    protected $fillable = [
        'target_type',
        'target_id',
        'target_name',
        'check_category',
        'status',
        'is_healthy',
        'http_status',
        'login_status',
        'response_time_ms',
        'cpu_usage',
        'ram_usage',
        'disk_usage',
        'summary',
        'details',
        'checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'is_healthy' => 'boolean',
            'http_status' => 'integer',
            'response_time_ms' => 'integer',
            'cpu_usage' => 'float',
            'ram_usage' => 'float',
            'disk_usage' => 'float',
            'details' => 'array',
            'checked_at' => 'datetime',
        ];
    }
}
