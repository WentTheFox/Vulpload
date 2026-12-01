<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs the scheduler to run: `php artisan schedule:work` in a container, or `* * * * * php artisan schedule:run` in cron
Schedule::command('domains:reverify')->hourly()->withoutOverlapping();

// The queue (QUEUE_CONNECTION=database) is drained here, so the scheduler is the only background process there is: a run
// works until the queue is empty or nearly a minute has passed, and the next minute's run takes over. Failed jobs are kept a week.
Schedule::command('queue:work --stop-when-empty --max-time=55')->everyMinute()->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->daily();
