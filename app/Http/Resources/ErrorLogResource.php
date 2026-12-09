<?php

namespace App\Http\Resources;

use App\Support\MonitorFormat;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ErrorLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rawLog = (string) ($this->technical_log ?? '');
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', $rawLog) ?: []),
            fn (string $line): bool => $line !== ''
        ));

        if (count($lines) === 0) {
            $lines = ['Tidak ada rincian log teknis yang tersimpan.'];
        }

        $catMeta = MonitorFormat::categoryMeta((string) $this->category, 'log');
        $latestTimestamp = $this->last_occurred_at ?? $this->occurred_at;

        return [
            'id' => $this->id,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id,
            'target_name' => $this->target_name,
            'category' => $this->category,
            'category_label' => $catMeta['label'],
            'category_tone' => $catMeta['tone'],
            'is_warn' => $catMeta['isWarn'],
            'http_code' => $this->http_code ?: 'N/A',
            'http_is_error' => ! empty($this->http_code) && ! str_starts_with((string) $this->http_code, '2') && $this->http_code !== 'N/A',
            'response_time_ms' => $this->response_time_ms,
            'formatted_response_time' => $this->response_time_ms !== null
                ? MonitorFormat::responseTime((int) $this->response_time_ms)
                : 'N/A',
            'initial_url' => $this->initial_url,
            'redirect_url' => $this->redirect_url,
            'technical_log' => $this->technical_log,
            'technical_log_lines' => $lines,
            'ai_summary' => $this->ai_summary,
            'ai_analyzed_at' => $this->ai_analyzed_at?->toIso8601String(),
            'formatted_ai_analyzed_at' => $this->ai_analyzed_at
                ? MonitorFormat::drawerTimestamp($this->ai_analyzed_at)
                : null,
            'detail_summary' => $this->buildDetailSummary($lines),
            'wa_sent' => (bool) $this->wa_sent,
            'status' => $this->status,
            'occurrence_count' => (int) ($this->occurrence_count ?? 1),
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'last_occurred_at' => $latestTimestamp?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolution_note' => $this->resolution_note,
            'formatted_occurred_table' => MonitorFormat::logTimestamp($latestTimestamp),
            'formatted_occurred_drawer' => MonitorFormat::drawerTimestamp($latestTimestamp),
            'formatted_time_wib' => MonitorFormat::timeWib($latestTimestamp, true),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, string>  $lines
     */
    protected function buildDetailSummary(array $lines): string
    {
        return match ($this->category) {
            'redirect_detected' => sprintf(
                'HTTP %s -> %s',
                preg_replace('/^(\d+).*/', '$1', (string) ($this->http_code ?: '302')),
                $this->redirect_url ?: '-'
            ),
            'login_failed' => sprintf(
                'POST %s — %s',
                parse_url((string) $this->initial_url, PHP_URL_PATH) ?: '/login',
                $this->http_code ?: 'Autentikasi Gagal'
            ),
            'vps_resource_full' => $lines[1] ?? $lines[0] ?? 'Penggunaan sumber daya melewati ambang batas',
            'content_defaced' => $lines[2] ?? $lines[0] ?? 'Konten HTTP 200 terindikasi defacement / spam oleh AI',
            'website_down' => sprintf(
                'GET %s — %s',
                parse_url((string) $this->initial_url, PHP_URL_PATH) ?: '/',
                $this->http_code ?: 'Tidak dapat diakses'
            ),
            default => $lines[0] ?? 'Insiden tercatat pada pemantauan sistem',
        };
    }
}
