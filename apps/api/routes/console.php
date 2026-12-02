<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('analytics:cleanup')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

Schedule::command('assets:cleanup')->everyMinute()->withoutOverlapping()->onOneServer();

Schedule::call(fn () => touch(sys_get_temp_dir().'/scheduler-heartbeat'))->everyMinute();
