<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Illuminate\Contracts\Encryption\DecryptException;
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
            'fonnte_token' => SafeEncryptedString::class,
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
            'is_active' => true,
            'trigger_website_down' => false,
            'trigger_redirect' => false,
            'trigger_login_failed' => false,
            'trigger_vps_full' => false,
            'alert_cooldown_minutes' => 60,
            'notify_on_recovery' => false,
        ]);
    }

    /**
     * Safely decrypt the stored Fonnte token without crashing if encrypted under another APP_KEY.
     */
    public function safeFonnteToken(): string
    {
        try {
            return (string) ($this->fonnte_token ?? '');
        } catch (DecryptException) {
            return '';
        }
    }

    /**
     * Detect whether a stored encrypted token exists in DB but cannot be decrypted with current APP_KEY.
     */
    public function hasUnreadableToken(): bool
    {
        $raw = $this->getRawOriginal('fonnte_token') ?? ($this->attributes['fonnte_token'] ?? null);

        return is_string($raw) && $raw !== '' && $this->safeFonnteToken() === '';
    }
}
