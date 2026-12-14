<?php

namespace App\Jobs;

use App\Models\SeoProperty;
use App\Models\VpsServer;
use App\Models\Website;
use App\Services\SeoIndexingService;
use App\Services\SeoUrlDiscoveryService;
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
        SeoIndexingService $seoIndexingService,
        SeoUrlDiscoveryService $seoUrlDiscoveryService
    ): void {
        if ($this->targetType === 'website') {
            $website = Website::query()->find($this->targetId);
            if ($website) {
                $websiteMonitorService->checkWebsite($website);
                if (! app()->runningUnitTests() && $website->check_category === 'live_and_indexing') {
                    $property = SeoProperty::query()->where('website_id', $website->id)->first();
                    if ($property && $property->urls()->count() <= 1) {
                        try {
                            $seoUrlDiscoveryService->discoverForWebsite($website);
                        } catch (\Throwable) {
                            // Never fail monitoring check if discovery times out
                        }
                    }
                }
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
