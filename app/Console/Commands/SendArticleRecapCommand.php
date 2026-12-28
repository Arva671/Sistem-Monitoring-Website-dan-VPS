<?php

namespace App\Console\Commands;

use App\Services\FonnteService;
use Illuminate\Console\Command;

class SendArticleRecapCommand extends Command
{
    protected $signature = 'articles:send-recap {--date= : Tanggal artikel (YYYY-MM-DD, default hari ini WIB)}';

    protected $description = 'Ambil artikel terbaru dari internal.ardata.co.id, sinkronkan ke SEO URL, dan kirim rekap harian ke WhatsApp.';

    public function __construct(
        protected FonnteService $fonnteService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $date = $this->option('date');
        $result = $this->fonnteService->sendDailyArticlesRecap(is_string($date) && $date !== '' ? $date : null);

        $this->info($result['message']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
