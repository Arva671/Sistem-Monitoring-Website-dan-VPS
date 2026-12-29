<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('monitor:run')
    ->everyMinute()
    ->withoutOverlapping(10);

Schedule::command('articles:send-recap --auto')
    ->dailyAt('21:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(10);

Schedule::command('monitor:prune-logs --days=30')
    ->dailyAt('02:00');

Schedule::command('seo:check-indexing --limit=50')
    ->hourly()
    ->withoutOverlapping(20);

Schedule::command('seo:run-audit --limit=50')
    ->hourly()
    ->withoutOverlapping(20);

Schedule::command('seo:sync-gsc-cwv')
    ->dailyAt('03:15')
    ->withoutOverlapping(30);
