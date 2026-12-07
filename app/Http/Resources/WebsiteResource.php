<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WebsiteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'domain' => parse_url($this->url, PHP_URL_HOST) ?: $this->url,
            'tech_stack' => $this->tech_stack,
            'check_category' => $this->check_category,
            'login_endpoint_url' => $this->login_endpoint_url,
            'dummy_email' => $this->dummy_email,
            'has_dummy_password' => ! empty($this->dummy_password),
            'check_interval_minutes' => $this->check_interval_minutes,
            'http_status' => $this->http_status,
            'live_status' => $this->live_status,
            'redirect_target_url' => $this->redirect_target_url,
            'login_status' => $this->login_status,
            'response_time_ms' => $this->response_time_ms,
            'is_problematic' => $this->isProblematic(),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
