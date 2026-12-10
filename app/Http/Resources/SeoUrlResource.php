<?php

namespace App\Http\Resources;

use App\Support\MonitorFormat;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SeoUrlResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $latestCheck = $this->whenLoaded('latestCheck');
        $rawMeta = is_array($latestCheck?->raw_meta) ? $latestCheck->raw_meta : [];
        $auditMeta = is_array($rawMeta['audit'] ?? null) ? $rawMeta['audit'] : [];
        $gscMeta = is_array($rawMeta['gsc'] ?? null) ? $rawMeta['gsc'] : [];
        $serpMeta = is_array($rawMeta['serp'] ?? null) ? $rawMeta['serp'] : [];

        $statusMeta = $this->resolveStatusMeta((string) $this->index_status);
        $methodUsed = $latestCheck?->method_used ?? 'technical_only';

        $methodLabel = match ($methodUsed) {
            'gsc_api' => 'GSC API (Resmi)',
            default => 'Audit Teknis',
        };

        $lastCrawlDisplay = $this->last_crawl_time
            ? MonitorFormat::logTimestamp($this->last_crawl_time).' WIB'
            : '-';

        return [
            'id' => $this->id,
            'seo_property_id' => $this->seo_property_id,
            'property_name' => $this->whenLoaded('property', fn (): ?string => $this->property?->name),
            'url' => $this->url,
            'short_path' => $this->extractShortDisplay((string) $this->url),
            'source' => $this->source,
            'index_status' => $this->index_status,
            'status_label' => $statusMeta['label'],
            'status_tone' => $statusMeta['tone'],
            'method_used' => $methodUsed,
            'method_label' => $methodLabel,
            'last_verdict' => $this->last_verdict,
            'coverage_state' => $this->coverage_state,
            'http_status' => $this->http_status,
            'is_indexable' => (bool) $this->is_indexable,
            'robots_allowed' => $latestCheck ? (bool) $latestCheck->robots_allowed : true,
            'has_noindex' => $latestCheck ? (bool) $latestCheck->has_noindex : false,
            'canonical_matches' => $latestCheck ? (bool) $latestCheck->canonical_matches : true,
            'canonical_url' => $this->canonical_url,
            'blocking_reason' => $this->blocking_reason,
            'in_sitemap' => (bool) $this->in_sitemap,
            'title' => $auditMeta['title'] ?? null,
            'has_meta_description' => (bool) ($auditMeta['has_meta_description'] ?? false),
            'final_url' => $auditMeta['final_url'] ?? $this->url,
            'is_redirected' => (bool) ($auditMeta['is_redirected'] ?? false),
            'google_canonical' => $gscMeta['google_canonical'] ?? null,
            'user_canonical' => $gscMeta['user_canonical'] ?? null,
            'serp_position' => $serpMeta['position'] ?? null,
            'serp_matched_url' => $serpMeta['matched_url'] ?? null,
            'diagnosis_summary' => $latestCheck?->diagnosis_summary ?? 'Belum pernah diperiksa. Klik "Cek Sekarang" untuk memulai audit teknis dan cek indeks.',
            'recommended_action' => $latestCheck?->recommended_action ?? 'Jalankan pengecekan untuk mendapatkan rekomendasi tindakan.',
            'formatted_last_crawl' => $lastCrawlDisplay,
            'formatted_last_checked' => $this->last_checked_at
                ? MonitorFormat::drawerTimestamp($this->last_checked_at)
                : 'Belum dicek',
            'formatted_last_checked_short' => $this->last_checked_at
                ? MonitorFormat::logTimestamp($this->last_checked_at)
                : 'Belum dicek',
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    protected function resolveStatusMeta(string $status): array
    {
        return match ($status) {
            'indexed' => ['label' => 'Terindeks GSC', 'tone' => 'tone-ok'],
            'indexable' => ['label' => 'Indexable (Teknis OK)', 'tone' => 'tone-ok'],
            'deindexed' => ['label' => 'De-indexed', 'tone' => 'tone-danger'],
            'blocked_technical' => ['label' => 'Diblokir Teknis', 'tone' => 'tone-warn'],
            'not_indexed_yet' => ['label' => 'Belum Terindeks', 'tone' => 'tone-neutral'],
            default => ['label' => 'Menunggu Cek', 'tone' => 'tone-neutral'],
        };
    }

    protected function extractShortDisplay(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        $display = $host.($path !== '' ? $path : '/').($query !== '' ? '?'.$query : '');

        return $display !== '' ? $display : $url;
    }
}
