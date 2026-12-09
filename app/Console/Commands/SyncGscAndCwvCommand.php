<?php

namespace App\Console\Commands;

use App\Models\SeoProperty;
use App\Services\CoreWebVitalsService;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Console\Command;

class SyncGscAndCwvCommand extends Command
{
    protected $signature = 'seo:sync-gsc-cwv
        {--website= : ID website spesifik untuk disinkronkan}
        {--force : Jalankan tanpa menunggu interval 24 jam}';

    protected $description = 'Sinkronkan tren 28 hari Google Search Console & metrik Core Web Vitals (Mobile & Desktop).';

    public function __construct(
        protected GoogleSearchConsoleService $gscService,
        protected CoreWebVitalsService $cwvService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $websiteOption = $this->option('website');
        $force = (bool) $this->option('force');

        $properties = SeoProperty::query()
            ->active()
            ->when($websiteOption !== null, fn ($q) => $q->where('website_id', (int) $websiteOption))
            ->orderBy('id')
            ->get();

        $gscSynced = 0;
        $cwvChecked = 0;

        foreach ($properties as $property) {
            if ($property->hasGscCredentials()) {
                $dueGsc = $force
                    || $property->last_gsc_synced_at === null
                    || $property->last_gsc_synced_at->copy()->addHours(12)->lte(now());

                if ($dueGsc) {
                    $res = $this->gscService->syncSearchAnalyticsTrends($property, 28);
                    if ($res['ok']) {
                        $gscSynced++;
                    }
                }
            }

            if ($property->monitor_cwv && $this->cwvService->isApiKeyConfigured()) {
                $dueCwv = $force
                    || $property->last_cwv_checked_at === null
                    || $property->last_cwv_checked_at->copy()->addHours(20)->lte(now());

                if ($dueCwv) {
                    $this->cwvService->checkProperty($property);
                    $cwvChecked++;
                }
            }
        }

        $this->info(sprintf(
            'Sinkronisasi GSC & CWV selesai: %d properti tren GSC disinkronkan, %d properti CWV (Mobile & Desktop) diperiksa.',
            $gscSynced,
            $cwvChecked
        ));

        return self::SUCCESS;
    }
}
