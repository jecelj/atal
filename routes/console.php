<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\EuronauticCharter;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (EuronauticCharter::credentialsPath() !== '') {
    Schedule::command('euronautic:sync catalog')->dailyAt('03:00')->timezone('Europe/Ljubljana')
        ->withoutOverlapping(20)->appendOutputTo(storage_path('logs/euronautic-sync.log'));
    Schedule::command('euronautic:sync availability')->hourlyAt(12)
        ->withoutOverlapping(20)->appendOutputTo(storage_path('logs/euronautic-sync.log'));
}
