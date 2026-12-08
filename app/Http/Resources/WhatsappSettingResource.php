<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WhatsappSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $token = $this->resource->safeFonnteToken();
        $hasToken = $token !== '';
        $maskedToken = null;

        if ($hasToken) {
            $tail = mb_strlen($token) >= 4 ? mb_substr($token, -4) : $token;
            $maskedToken = 'fnt_••••••••••••••••'.$tail;
        }

        return [
            'id' => $this->id,
            'has_token' => $hasToken,
            'has_unreadable_token' => $this->resource->hasUnreadableToken(),
            'masked_token' => $maskedToken,
            'target_recipient' => (string) ($this->target_recipient ?? ''),
            'is_active' => true,
            'is_connected' => (bool) ($hasToken && ! empty($this->target_recipient)),
            'trigger_website_down' => (bool) $this->trigger_website_down,
            'trigger_redirect' => (bool) $this->trigger_redirect,
            'trigger_login_failed' => (bool) $this->trigger_login_failed,
            'trigger_vps_full' => (bool) $this->trigger_vps_full,
            'alert_cooldown_minutes' => (int) ($this->alert_cooldown_minutes ?? 60),
            'notify_on_recovery' => (bool) ($this->notify_on_recovery ?? true),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
