<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WebsiteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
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
            'has_dummy_password' => $this->resource->safeDummyPassword() !== '',
            'check_interval_minutes' => $this->check_interval_minutes,
            'is_active' => (bool) ($this->is_active ?? true),
            'is_maintenance' => (bool) ($this->is_maintenance ?? false),
            'expected_keyword' => $this->expected_keyword,
            'http_status' => $this->http_status,
            'live_status' => $this->live_status,
            'content_status' => $this->content_status ?? 'pending',
            'redirect_target_url' => $this->redirect_target_url,
            'login_status' => $this->login_status,
            'robots_txt_allowed' => $this->robots_txt_allowed,
            'meta_robots' => $this->meta_robots,
            'google_index_status' => $this->google_index_status,
            'response_time_ms' => $this->response_time_ms,
            'ssl_expires_at' => $this->ssl_expires_at?->toIso8601String(),
            'ssl_days_remaining' => $this->ssl_days_remaining !== null ? (int) $this->ssl_days_remaining : null,
            'consecutive_failures' => (int) ($this->consecutive_failures ?? 0),
            'is_problematic' => $this->isProblematic(),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
