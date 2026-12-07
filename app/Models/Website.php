<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Website extends Model
{
    protected $fillable = [
        'name',
        'url',
        'tech_stack',
        'check_category',
        'login_endpoint_url',
        'dummy_email',
        'dummy_password',
        'check_interval_minutes',
        'http_status',
        'live_status',
        'redirect_target_url',
        'login_status',
        'response_time_ms',
        'last_checked_at',
    ];

    protected $hidden = [
        'dummy_password',
    ];

    protected function casts(): array
    {
        return [
            'dummy_password' => 'encrypted',
            'check_interval_minutes' => 'integer',
            'http_status' => 'integer',
            'response_time_ms' => 'integer',
            'last_checked_at' => 'datetime',
        ];
    }

    public function errorLogs(): HasMany
    {
        return $this->hasMany(ErrorLog::class, 'target_id')
            ->where('target_type', 'website');
    }

    public function isProblematic(): bool
    {
        if (in_array($this->live_status, ['down', 'redirect'], true)) {
            return true;
        }

        return $this->check_category === 'live_and_system' && $this->login_status === 'failed';
    }
}
