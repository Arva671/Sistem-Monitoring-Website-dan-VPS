<?php

namespace App\Models\Concerns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

trait HasMonitoringSchedule
{
    /**
     * Scope query to active monitoring targets.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Determine whether this target is due for a scheduled check.
     */
    public function isDueForCheck(?Carbon $now = null): bool
    {
        if ($this->is_active === false) {
            return false;
        }

        if ($this->last_checked_at === null) {
            return true;
        }

        $interval = max(1, (int) ($this->check_interval_minutes ?? 5));
        $reference = $now ?? now();

        return $this->last_checked_at->copy()->addMinutes($interval)->lte($reference);
    }
}
