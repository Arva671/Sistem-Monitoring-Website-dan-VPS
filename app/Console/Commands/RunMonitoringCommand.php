<?php

namespace App\Console\Commands;

use App\Models\VpsServer;
use App\Models\Website;
use App\Services\FonnteService;
use App\Services\VpsMonitorService;
use App\Services\WebsiteMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RunMonitoringCommand extends Command
{
    protected $signature = 'monitor:run
        {--type=all : Jenis target yang diperiksa (all|websites|vps)}
        {--force : Abaikan interval pengecekan dan periksa semua target aktif}
        {--website= : ID website spesifik yang ingin diperiksa}
        {--vps= : ID server VPS spesifik yang ingin diperiksa}
        {--max-seconds=0 : Batas waktu eksekusi website check dalam detik (0 = tanpa batas)}';

    protected $description = 'Jalankan pengecekan berkala website, fungsi login, dan resource server VPS beserta alert WhatsApp Fonnte.';

    public function __construct(
        protected WebsiteMonitorService $websiteMonitorService,
        protected VpsMonitorService $vpsMonitorService,
        protected FonnteService $fonnteService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        Cache::put('monitor:scheduler_last_run', now()->timestamp, 180);

        $websiteId = $this->option('website');
        $vpsId = $this->option('vps');
        $force = (bool) $this->option('force');
        $type = strtolower((string) $this->option('type'));

        if ($websiteId !== null) {
            $website = Website::query()->find((int) $websiteId);
            if (! $website) {
                $this->error("Website dengan ID {$websiteId} tidak ditemukan.");

                return self::FAILURE;
            }

            $checked = $this->websiteMonitorService->checkWebsite($website);
            $this->info(sprintf(
                'Website "%s" selesai diperiksa: live=%s, login=%s (%d ms)',
                $checked->name,
                $checked->live_status,
                $checked->login_status,
                $checked->response_time_ms ?? 0
            ));

            return self::SUCCESS;
        }

        if ($vpsId !== null) {
            $vps = VpsServer::query()->find((int) $vpsId);
            if (! $vps) {
                $this->error("Server VPS dengan ID {$vpsId} tidak ditemukan.");

                return self::FAILURE;
            }

            $checked = $this->vpsMonitorService->checkServer($vps);
            $this->info(sprintf(
                'VPS "%s" selesai diperiksa: status=%s (CPU %.1f%%, RAM %.1f%%, Disk %.1f%%)',
                $checked->name,
                $checked->status,
                $checked->cpu_usage,
                $checked->ram_usage,
                $checked->disk_usage
            ));

            return self::SUCCESS;
        }

        if (! in_array($type, ['all', 'websites', 'vps'], true)) {
            $this->error('Opsi --type tidak valid. Gunakan: all, websites, atau vps.');

            return self::INVALID;
        }

        $maxSeconds = max(0, (int) $this->option('max-seconds'));

        if ($type === 'all' || $type === 'websites') {
            $webStats = $this->websiteMonitorService->checkDue($force, $maxSeconds > 0 ? $maxSeconds : null);
            $this->info(sprintf(
                'Website: %d dicek (%d normal, %d bermasalah, %d pulih), %d dilewati (belum jatuh tempo)%s.',
                $webStats['checked'],
                $webStats['healthy'],
                $webStats['incidents'],
                $webStats['resolved'],
                $webStats['skipped'],
                ! empty($webStats['budget_reached']) ? ', berhenti aman sebelum batas waktu' : ''
            ));
        }

        if ($type === 'all' || $type === 'vps') {
            $vpsStats = $this->vpsMonitorService->checkDue($force);
            $this->info(sprintf(
                'Server VPS: %d dicek (%d aman, %d warning/penuh, %d pulih), %d dilewati (belum jatuh tempo).',
                $vpsStats['checked'],
                $vpsStats['healthy'],
                $vpsStats['incidents'],
                $vpsStats['resolved'],
                $vpsStats['skipped']
            ));
        }

        if ($type === 'all' && ! app()->runningUnitTests() && ! Cache::has('articles:auto_recap_checked_recently')) {
            Cache::put('articles:auto_recap_checked_recently', true, 600);
            $recapResult = $this->fonnteService->sendScheduledArticlesRecap(allowTodayBefore21: false);
            if ($recapResult['sent']) {
                $this->info($recapResult['message']);
            }
        }

        return self::SUCCESS;
    }
}
