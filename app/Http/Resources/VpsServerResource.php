<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VpsServerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'ip_address' => $this->ip_address,
            'agent_endpoint_url' => $this->agent_endpoint_url,
            'threshold_percent' => $this->threshold_percent,
            'check_interval_minutes' => (int) ($this->check_interval_minutes ?? 5),
            'is_active' => (bool) ($this->is_active ?? true),
            'cpu_usage' => round((float) $this->cpu_usage, 1),
            'ram_usage' => round((float) $this->ram_usage, 1),
            'disk_usage' => round((float) $this->disk_usage, 1),
            'uptime' => $this->uptime,
            'status' => $this->status,
            'consecutive_failures' => (int) ($this->consecutive_failures ?? 0),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
