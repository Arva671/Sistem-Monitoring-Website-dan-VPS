<?php

namespace App\Console\Commands;

use App\Services\FonnteService;
use Illuminate\Console\Command;

class SendWhatsappRecapCommand extends Command
{
    protected $signature = 'monitor:whatsapp-recap
        {--hours=3 : Rentang waktu rekap error dalam jam (default: 3 jam)}';

    protected $description = 'Kirim rekap seluruh error dalam 3 jam terakhir ke WhatsApp melalui gateway Fonnte.';

    public function __construct(
        protected FonnteService $fonnteService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $result = $this->fonnteService->sendErrorRecap($hours);

        if ($result['sent']) {
            $this->info($result['reason']);

            return self::SUCCESS;
        }

        $this->line($result['reason']);

        return self::SUCCESS;
    }
}
