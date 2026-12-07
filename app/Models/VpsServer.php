<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VpsServer extends Model
{
    protected $table = 'vps_servers';

    protected $fillable = [
        'name',
        'ip_address',
        'agent_endpoint_url',
        'threshold_percent',
        'cpu_usage',
        'ram_usage',
        'disk_usage',
        'uptime',
        'status',
        'last_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'threshold_percent' => 'integer',
            'cpu_usage' => 'float',
            'ram_usage' => 'float',
            'disk_usage' => 'float',
            'last_checked_at' => 'datetime',
        ];
    }

    public function errorLogs(): HasMany
    {
        return $this->hasMany(ErrorLog::class, 'target_id')
            ->where('target_type', 'vps');
    }
}
