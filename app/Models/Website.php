<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use App\Models\Concerns\HasMonitoringSchedule;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Website extends Model
{
    use HasMonitoringSchedule;

    protected $fillable = [
        'name',
        'url',
        'tech_stack',
        'check_category',
        'login_endpoint_url',
        'dummy_email',
        'dummy_password',
        'check_interval_minutes',
        'is_active',
        'is_maintenance',
        'expected_keyword',
        'http_status',
        'live_status',
        'content_status',
        'redirect_target_url',
        'login_status',
        'response_time_ms',
        'ssl_expires_at',
        'ssl_days_remaining',
        'canonical_url',
        'canonical_status',
        'robots_txt_allowed',
        'meta_robots',
        'google_index_status',
        'google_indexed_at',
        'seo_checked_at',
        'seo_issues',
        'consecutive_failures',
        'last_checked_at',
    ];

    protected $hidden = [
        'dummy_password',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dummy_password' => SafeEncryptedString::class,
            'check_interval_minutes' => 'integer',
            'is_active' => 'boolean',
            'is_maintenance' => 'boolean',
            'http_status' => 'integer',
            'response_time_ms' => 'integer',
            'ssl_expires_at' => 'datetime',
            'ssl_days_remaining' => 'integer',
            'robots_txt_allowed' => 'boolean',
            'google_indexed_at' => 'datetime',
            'seo_checked_at' => 'datetime',
            'seo_issues' => 'array',
            'consecutive_failures' => 'integer',
            'last_checked_at' => 'datetime',
        ];
    }

    public function errorLogs(): HasMany
    {
        return $this->hasMany(ErrorLog::class, 'target_id')
            ->where('target_type', 'website');
    }

    public function monitoringLogs(): HasMany
    {
        return $this->hasMany(MonitoringLog::class, 'target_id')
            ->where('target_type', 'website');
    }

    public function alertHistories(): HasMany
    {
        return $this->hasMany(AlertHistory::class, 'target_id')
            ->where('target_type', 'website');
    }

    public function seoProperty(): HasOne
    {
        return $this->hasOne(SeoProperty::class, 'website_id');
    }

    public function isProblematic(): bool
    {
        if (in_array($this->live_status, ['down', 'redirect'], true)) {
            return true;
        }

        return in_array($this->check_category, ['live_and_system', 'live_and_indexing'], true)
            && $this->login_status === 'failed';
    }

    public function isHealthy(): bool
    {
        return $this->live_status === 'online' && ! $this->isProblematic();
    }

    /**
     * Safely decrypt dummy login password without crashing if encrypted under another APP_KEY.
     */
    public function safeDummyPassword(): string
    {
        try {
            return (string) ($this->dummy_password ?? '');
        } catch (DecryptException) {
            return '';
        }
    }
}
