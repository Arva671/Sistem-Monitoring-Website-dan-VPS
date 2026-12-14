<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Database\Eloquent\Model;
use Throwable;

class SeoSetting extends Model
{
    protected $fillable = [
        'gsc_service_account_json',
    ];

    protected $hidden = [
        'gsc_service_account_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gsc_service_account_json' => SafeEncryptedString::class,
        ];
    }

    private const CONTAINER_CACHE_KEY = 'seo_setting.current_instance';

    protected static function booted(): void
    {
        static::saved(fn () => static::flushCurrentCache());
        static::deleted(fn () => static::flushCurrentCache());
    }

    public static function flushCurrentCache(): void
    {
        if (app()->bound(self::CONTAINER_CACHE_KEY)) {
            app()->forgetInstance(self::CONTAINER_CACHE_KEY);
        }
    }

    public static function current(): self
    {
        if (app()->bound(self::CONTAINER_CACHE_KEY)) {
            return app()->make(self::CONTAINER_CACHE_KEY);
        }

        $row = static::query()->first();
        if ($row !== null && ! empty($row->gsc_service_account_json)) {
            app()->instance(self::CONTAINER_CACHE_KEY, $row);

            return $row;
        }

        $envJson = trim((string) config('services.gsc.service_account_json', ''));

        $resolved = $row ?? new static([
            'gsc_service_account_json' => $envJson !== '' ? $envJson : null,
        ]);
        app()->instance(self::CONTAINER_CACHE_KEY, $resolved);

        return $resolved;
    }

    public function resolvedJson(): ?string
    {
        $stored = trim((string) $this->gsc_service_account_json);
        if ($stored !== '') {
            return $stored;
        }

        $envJson = trim((string) config('services.gsc.service_account_json', ''));

        return $envJson !== '' ? $envJson : null;
    }

    public function hasGscServiceAccount(): bool
    {
        return $this->resolvedJson() !== null;
    }

    public function clientEmail(): ?string
    {
        $json = $this->resolvedJson();
        if ($json === null) {
            return null;
        }

        try {
            $parsed = app(GoogleSearchConsoleService::class)->parseServiceAccountJson($json);

            return $parsed['client_email'];
        } catch (Throwable) {
            return null;
        }
    }
}
