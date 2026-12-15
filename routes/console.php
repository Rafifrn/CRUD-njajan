<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run by `php artisan schedule:work` in the compose `scheduler` service (Laravel 12 Task Scheduling).
// withoutOverlapping: a slow run never stacks on the next minute; onOneServer: safe if a second scheduler is ever started
// (both need an atomic-lock cache store; CACHE_STORE=database provides one).
Schedule::command('orders:complete-ready')->everyMinute()->withoutOverlapping()->onOneServer();

// Midtrans safety net (missed/late notification, expired Snap tokens); a no-op while MIDTRANS_ENABLED=false. Same scheduler service as above.
Schedule::command('payments:reconcile')->everyMinute()->withoutOverlapping()->onOneServer();
