<?php

namespace App\Jobs;

use App\Models\VpsServer;
use App\Models\Website;
use App\Services\SeoIndexingService;
use App\Services\VpsMonitorService;
use App\Services\WebsiteMonitorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunMonitoringCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(
        public string $targetType,
        public int $targetId
    ) {}

    public function handle(
        WebsiteMonitorService $websiteMonitorService,
        VpsMonitorService $vpsMonitorService,
        SeoIndexingService $seoIndexingService
    ): void {
        if ($this->targetType === 'website') {
            $website = Website::query()->find($this->targetId);
            if ($website) {
                $websiteMonitorService->checkWebsite($website);
            }

            return;
        }

        if ($this->targetType === 'seo') {
            $website = Website::query()->find($this->targetId);
            if ($website) {
                $seoIndexingService->checkWebsite($website);
            }

            return;
        }

        if ($this->targetType === 'vps') {
            $vps = VpsServer::query()->find($this->targetId);
            if ($vps) {
                $vpsMonitorService->checkServer($vps);
            }
        }
    }
}
