<?php

namespace App\Services;

use App\Jobs\AnalyzeErrorLogJob;
use App\Models\ErrorLog;
use App\Models\VpsServer;
use App\Models\Website;

class IncidentService
{
    public function __construct(
        protected FonnteService $fonnteService,
        protected ?AiDiagnosisService $aiDiagnosisService = null
    ) {
        $this->aiDiagnosisService ??= new AiDiagnosisService;
    }

    /**
     * Create a new incident or update an active unresolved incident with matching fingerprint,
     * applying cooldown-aware Fonnte WhatsApp alerting to prevent alert spam.
     *
     * @param  array{
     *     category: string,
     *     http_code?: string|null,
     *     response_time_ms?: int|null,
     *     initial_url?: string|null,
     *     redirect_url?: string|null,
     *     technical_log?: string|null,
     *     ai_summary?: string|null
     * }  $attributes
     */
    public function recordOrUpdateIncident(
        string $targetType,
        int $targetId,
        string $targetName,
        array $attributes,
        ?string $extraUsageSummary = null
    ): ErrorLog {
        $category = $attributes['category'];
        $fingerprint = ErrorLog::makeFingerprint($targetType, $targetId, $category);
        $now = now();
        $providedAiSummary = isset($attributes['ai_summary']) && is_string($attributes['ai_summary']) && trim($attributes['ai_summary']) !== ''
            ? trim($attributes['ai_summary'])
            : null;

        $existing = ErrorLog::query()
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('category', $category)
            ->where('status', 'unresolved')
            ->latest('id')
            ->first();

        if ($existing) {
            $previousLog = (string) ($existing->technical_log ?? '');
            $previousHttpCode = (string) ($existing->http_code ?? '');
            $nextLog = (string) ($attributes['technical_log'] ?? $existing->technical_log ?? '');
            $nextHttpCode = (string) ($attributes['http_code'] ?? $existing->http_code ?? '');

            $updateData = [
                'target_name' => $targetName,
                'fingerprint' => $fingerprint,
                'http_code' => $attributes['http_code'] ?? $existing->http_code,
                'response_time_ms' => $attributes['response_time_ms'] ?? $existing->response_time_ms,
                'initial_url' => $attributes['initial_url'] ?? $existing->initial_url,
                'redirect_url' => $attributes['redirect_url'] ?? null,
                'technical_log' => $attributes['technical_log'] ?? $existing->technical_log,
                'occurrence_count' => $existing->occurrence_count + 1,
                'last_occurred_at' => $now,
            ];

            if ($providedAiSummary !== null) {
                $updateData['ai_summary'] = $providedAiSummary;
                $updateData['ai_analyzed_at'] = $now;
            }

            $existing->update($updateData);

            $detailsChanged = $previousLog !== $nextLog || $previousHttpCode !== $nextHttpCode;
            $isStale = $existing->ai_analyzed_at === null || $existing->ai_analyzed_at->lt($now->copy()->subHours(6));

            if ($providedAiSummary === null && (empty($existing->ai_summary) || $detailsChanged || $isStale)) {
                AnalyzeErrorLogJob::dispatch($existing->id, $detailsChanged);
            }

            // Notifikasi WhatsApp tidak dikirim langsung per error;
            // seluruh insiden direkap otomatis setiap 3 jam melalui `monitor:whatsapp-recap`.

            return $existing->fresh();
        }

        $log = ErrorLog::query()->create([
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_name' => $targetName,
            'category' => $category,
            'fingerprint' => $fingerprint,
            'http_code' => $attributes['http_code'] ?? null,
            'response_time_ms' => $attributes['response_time_ms'] ?? null,
            'initial_url' => $attributes['initial_url'] ?? null,
            'redirect_url' => $attributes['redirect_url'] ?? null,
            'technical_log' => $attributes['technical_log'] ?? null,
            'ai_summary' => $providedAiSummary,
            'ai_analyzed_at' => $providedAiSummary !== null ? $now : null,
            'wa_sent' => false,
            'status' => 'unresolved',
            'occurrence_count' => 1,
            'occurred_at' => $now,
            'last_occurred_at' => $now,
        ]);

        if ($providedAiSummary === null) {
            AnalyzeErrorLogJob::dispatch($log->id);
        }

        // Notifikasi WhatsApp tidak dikirim langsung per error;
        // seluruh insiden direkap otomatis setiap 3 jam melalui `monitor:whatsapp-recap`.

        return $log->fresh();
    }

    protected function isTargetInMaintenance(string $targetType, int $targetId): bool
    {
        if ($targetType === 'website') {
            return (bool) Website::query()->whereKey($targetId)->value('is_maintenance');
        }

        if ($targetType === 'vps') {
            return (bool) VpsServer::query()->whereKey($targetId)->value('is_maintenance');
        }

        return false;
    }

    /**
     * Auto-resolve open incidents when a target recovers, optionally sending one recovery WhatsApp notice.
     *
     * @param  array<int, string>|null  $categories
     */
    public function resolveTargetIncidents(
        string $targetType,
        int $targetId,
        string $targetName,
        ?string $recoverySummary = null,
        ?array $categories = null,
        bool $sendRecoveryAlert = true
    ): int {
        $query = ErrorLog::query()
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('status', 'unresolved');

        if ($categories !== null && $categories !== []) {
            $query->whereIn('category', $categories);
        }

        $openLogs = $query->get();

        if ($openLogs->isEmpty()) {
            return 0;
        }

        $hadWaAlert = $openLogs->contains(fn (ErrorLog $log): bool => (bool) $log->wa_sent);
        $resolvedAt = now();

        ErrorLog::query()
            ->whereIn('id', $openLogs->pluck('id'))
            ->update([
                'status' => 'resolved',
                'resolved_at' => $resolvedAt,
                'resolution_note' => 'Pulih otomatis pada pengecekan berkala.',
                'updated_at' => $resolvedAt,
            ]);

        // Notifikasi pemulihan individual tidak dikirim agar tidak spam;
        // status insiden (aktif / pulih) terangkum dalam rekap WhatsApp setiap 3 jam.

        return $openLogs->count();
    }

    /**
     * Resolve open logs and clear dangling target_id references when a monitoring target is deleted.
     */
    public function detachDeletedTarget(string $targetType, int $targetId): void
    {
        $now = now();

        ErrorLog::query()
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('status', 'unresolved')
            ->update([
                'status' => 'resolved',
                'resolved_at' => $now,
                'resolution_note' => 'Target pemantauan telah dihapus.',
                'updated_at' => $now,
            ]);

        ErrorLog::query()
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->update([
                'target_id' => null,
                'updated_at' => $now,
            ]);
    }
}
