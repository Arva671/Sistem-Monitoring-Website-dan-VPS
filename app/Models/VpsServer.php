<?php

namespace App\Models;

use App\Models\Concerns\HasMonitoringSchedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VpsServer extends Model
{
    use HasMonitoringSchedule;

    protected $table = 'vps_servers';

    protected $fillable = [
        'name',
        'ip_address',
        'agent_endpoint_url',
        'threshold_percent',
        'check_interval_minutes',
        'is_active',
        'cpu_usage',
        'ram_usage',
        'disk_usage',
        'uptime',
        'status',
        'consecutive_failures',
        'last_checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'threshold_percent' => 'integer',
            'check_interval_minutes' => 'integer',
            'is_active' => 'boolean',
            'cpu_usage' => 'float',
            'ram_usage' => 'float',
            'disk_usage' => 'float',
            'consecutive_failures' => 'integer',
            'last_checked_at' => 'datetime',
        ];
    }

    public function errorLogs(): HasMany
    {
        return $this->hasMany(ErrorLog::class, 'target_id')
            ->where('target_type', 'vps');
    }

    public function monitoringLogs(): HasMany
    {
        return $this->hasMany(MonitoringLog::class, 'target_id')
            ->where('target_type', 'vps');
    }

    public function alertHistories(): HasMany
    {
        return $this->hasMany(AlertHistory::class, 'target_id')
            ->where('target_type', 'vps');
    }
}
