<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('reminders:dispatch')->everyMinute()->withoutOverlapping()->timezone('Asia/Jakarta');
Schedule::command('queue:sweep')->everyMinute();
Schedule::command('confirm:expire')->everyMinute();
Schedule::command('retention:prune')->dailyAt('02:00')->timezone('Asia/Jakarta');
Schedule::command('units:purge-notes')->dailyAt('02:30')->timezone('Asia/Jakarta');
Schedule::command('data:export --actor=system')->monthlyOn(1, '02:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('prayer:generate')->yearlyOn(12, 1, '03:00')->timezone('Asia/Jakarta');
