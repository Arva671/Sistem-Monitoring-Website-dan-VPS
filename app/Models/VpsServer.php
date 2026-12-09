<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use App\Models\Concerns\HasMonitoringSchedule;
use App\Services\VpsMonitorService;
use Illuminate\Contracts\Encryption\DecryptException;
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
        'agent_token',
        'threshold_percent',
        'ram_total_gb',
        'ram_used_gb',
        'ram_free_gb',
        'disk_total_gb',
        'disk_used_gb',
        'disk_free_gb',
        'check_interval_minutes',
        'is_active',
        'is_maintenance',
        'cpu_usage',
        'ram_usage',
        'disk_usage',
        'uptime',
        'status',
        'consecutive_failures',
        'last_checked_at',
    ];

    protected $hidden = [
        'agent_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agent_token' => SafeEncryptedString::class,
            'threshold_percent' => 'integer',
            'ram_total_gb' => 'float',
            'ram_used_gb' => 'float',
            'ram_free_gb' => 'float',
            'disk_total_gb' => 'float',
            'disk_used_gb' => 'float',
            'disk_free_gb' => 'float',
            'check_interval_minutes' => 'integer',
            'is_active' => 'boolean',
            'is_maintenance' => 'boolean',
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

    public function safeAgentToken(): string
    {
        try {
            return trim((string) ($this->agent_token ?? ''));
        } catch (DecryptException) {
            return '';
        }
    }

    /**
     * Resolve the accurate display status so a VPS with plenty of free resources
     * never misleadingly displays "warning" when the issue is an unreachable agent
     * or a stale status value.
     */
    public function resolvedStatus(): string
    {
        $status = (string) ($this->status ?? 'pending');

        if ($status === 'warning' && $this->last_checked_at !== null) {
            $resourceStatus = VpsMonitorService::evaluateResourceStatus(
                (float) ($this->cpu_usage ?? 0),
                (float) ($this->ram_usage ?? 0),
                (float) ($this->disk_usage ?? 0),
                (int) ($this->threshold_percent ?? 85)
            );

            if ($resourceStatus === 'aman') {
                return ((int) ($this->consecutive_failures ?? 0)) > 0 ? 'offline' : 'aman';
            }
        }

        return $status;
    }
}
