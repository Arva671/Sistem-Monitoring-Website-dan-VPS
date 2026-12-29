<?php

namespace App\Console\Commands;

use App\Services\FonnteService;
use Illuminate\Console\Command;

class SendArticleRecapCommand extends Command
{
    protected $signature = 'articles:send-recap
        {--date= : Tanggal artikel (YYYY-MM-DD, default hari ini WIB)}
        {--auto : Mode jadwal otomatis 21:00 WIB dengan proteksi duplikat dan catch-up lewat tengah malam}';

    protected $description = 'Ambil artikel terbaru dari internal.ardata.co.id, sinkronkan ke SEO URL, dan kirim rekap harian ke WhatsApp.';

    public function __construct(
        protected FonnteService $fonnteService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $date = $this->option('date');
        $hasExplicitDate = is_string($date) && trim($date) !== '';

        $result = ($this->option('auto') && ! $hasExplicitDate)
            ? $this->fonnteService->sendScheduledArticlesRecap(allowTodayBefore21: true)
            : $this->fonnteService->sendDailyArticlesRecap($hasExplicitDate ? trim((string) $date) : null);

        $this->info($result['message']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
