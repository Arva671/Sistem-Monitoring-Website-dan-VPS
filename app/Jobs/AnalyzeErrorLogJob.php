<?php

namespace App\Jobs;

use App\Models\ErrorLog;
use App\Services\AiDiagnosisService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AnalyzeErrorLogJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(
        public int $errorLogId,
        public bool $forceRefresh = false
    ) {}

    public function handle(AiDiagnosisService $aiDiagnosisService): void
    {
        $errorLog = ErrorLog::query()->find($this->errorLogId);
        if (! $errorLog) {
            return;
        }

        $aiDiagnosisService->analyzeIncident($errorLog, $this->forceRefresh);
    }
}
