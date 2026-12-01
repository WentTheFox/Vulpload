<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs the scheduler to run: `php artisan schedule:work` in a container, or `* * * * * php artisan schedule:run` in cron
Schedule::command('domains:reverify')->hourly()->withoutOverlapping();
