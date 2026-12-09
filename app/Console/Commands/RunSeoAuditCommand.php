<?php

namespace App\Console\Commands;

use App\Models\SeoProperty;
use App\Services\SeoIndexingService;
use Illuminate\Console\Command;

class RunSeoAuditCommand extends Command
{
    protected $signature = 'seo:run-audit
        {--website= : ID website spesifik yang ingin diaudit}
        {--force : Abaikan interval cek properti}
        {--limit=50 : Maksimum URL per eksekusi untuk menjaga kuota GSC API}';

    protected $description = 'Jalankan audit teknis SEO (Indexability, Canonical, robots.txt + AI Crawlers, GSC URL Inspection).';

    public function __construct(
        protected SeoIndexingService $seoIndexingService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $websiteOption = $this->option('website');
        $propertyId = null;

        if ($websiteOption !== null) {
            $property = SeoProperty::query()->where('website_id', (int) $websiteOption)->first();
            if (! $property) {
                $this->error("Properti SEO untuk Website ID {$websiteOption} tidak ditemukan.");

                return self::FAILURE;
            }
            $propertyId = $property->id;
        }

        $stats = $this->seoIndexingService->checkDue(
            $propertyId,
            (bool) $this->option('force'),
            max(1, (int) $this->option('limit'))
        );

        $this->info(sprintf(
            'SEO Audit: %d properti, %d URL dicek (%d terindeks, %d belum terindeks, %d diblokir teknis, %d de-indexed).',
            $stats['properties_checked'],
            $stats['urls_checked'],
            $stats['indexed'],
            $stats['not_indexed_yet'],
            $stats['blocked'],
            $stats['deindexed']
        ));

        return self::SUCCESS;
    }
}
