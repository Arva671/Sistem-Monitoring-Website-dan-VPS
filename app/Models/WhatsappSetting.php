<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappSetting extends Model
{
    protected $fillable = [
        'fonnte_token',
        'target_recipient',
        'is_active',
        'trigger_website_down',
        'trigger_redirect',
        'trigger_login_failed',
        'trigger_vps_full',
        'alert_cooldown_minutes',
        'notify_on_recovery',
    ];

    protected $hidden = [
        'fonnte_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fonnte_token' => 'encrypted',
            'is_active' => 'boolean',
            'trigger_website_down' => 'boolean',
            'trigger_redirect' => 'boolean',
            'trigger_login_failed' => 'boolean',
            'trigger_vps_full' => 'boolean',
            'alert_cooldown_minutes' => 'integer',
            'notify_on_recovery' => 'boolean',
        ];
    }

    /**
     * Retrieve the stored singleton setting or a non-persisted default model
     * without inserting any hardcoded dummy credentials.
     */
    public static function current(): self
    {
        return static::query()->first() ?? new static([
            'fonnte_token' => null,
            'target_recipient' => null,
            'is_active' => false,
            'trigger_website_down' => true,
            'trigger_redirect' => true,
            'trigger_login_failed' => true,
            'trigger_vps_full' => true,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => true,
        ]);
    }
}
