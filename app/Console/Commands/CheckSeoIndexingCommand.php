<?php

namespace App\Console\Commands;

use App\Models\SeoProperty;
use App\Services\SeoIndexingService;
use Illuminate\Console\Command;

class CheckSeoIndexingCommand extends Command
{
    protected $signature = 'seo:check-indexing
        {--property= : ID properti SEO spesifik yang ingin dicek}
        {--force : Abaikan interval cek properti}
        {--limit=50 : Maksimum URL yang dicek per eksekusi untuk menjaga kuota API}';

    protected $description = 'Jalankan audit teknis SEO dan verifikasi Live Indexing (GSC URL Inspection API / SERP API).';

    public function __construct(
        protected SeoIndexingService $seoIndexingService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $propertyOption = $this->option('property');
        $propertyId = $propertyOption !== null ? (int) $propertyOption : null;
        $force = (bool) $this->option('force');
        $limit = max(1, (int) $this->option('limit'));

        if ($propertyId !== null && ! SeoProperty::query()->whereKey($propertyId)->exists()) {
            $this->error("Properti SEO dengan ID {$propertyId} tidak ditemukan.");

            return self::FAILURE;
        }

        $stats = $this->seoIndexingService->checkDue($propertyId, $force, $limit);

        $this->info(sprintf(
            'SEO Indexing: %d properti, %d URL dicek (%d terindeks, %d belum terindeks, %d diblokir teknis, %d de-indexed).',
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
