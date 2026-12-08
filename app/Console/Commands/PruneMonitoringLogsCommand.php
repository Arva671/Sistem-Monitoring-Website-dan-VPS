<?php

namespace App\Console\Commands;

use App\Models\MonitoringLog;
use Illuminate\Console\Command;

class PruneMonitoringLogsCommand extends Command
{
    protected $signature = 'monitor:prune-logs {--days=30 : Jumlah hari retensi data monitoring_logs}';

    protected $description = 'Menghapus riwayat monitoring_logs yang lebih lama dari batas hari retensi.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);

        $deleted = MonitoringLog::query()
            ->where('checked_at', '<', $cutoff)
            ->delete();

        $this->info(sprintf('Berhasil menghapus %d baris monitoring_logs lebih lama dari %d hari.', $deleted, $days));

        return self::SUCCESS;
    }
}
