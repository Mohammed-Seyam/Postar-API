<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Production (Hostinger) disables proc_open, so Schedule::command() cannot be
| used: it starts every command in a subprocess. run() executes the command
| inside the schedule:run process instead. Tasks run one after another in the
| order below, so keep the time-sensitive ones first.
|
| Do not use Schedule::command(), Schedule::exec() or runInBackground().
*/
$run = fn (string $command) => Schedule::call(function () use ($command) {
    if (Artisan::call($command) === 0) {
        return true;
    }

    Log::error("Scheduled command failed: {$command}", ['output' => trim(Artisan::output())]);

    return false;
})->name($command);

$run('postar:publish-scheduled')->everyMinute();
$run('entitlements:apply')->everyFiveMinutes();
$run('postar:check-processing-posts')->everyFiveMinutes();
$run('postar:poll-analytics')->everySixHours();
$run('tiktok:refresh-tokens')->hourly();
$run('instagram:refresh-tokens')->daily();

// Security: Purge expired password reset tokens
$run('auth:purge-expired-reset-tokens')->daily();

// Sync canceled subscriptions daily
$run('subscriptions:sync-canceled')->daily();

// Security: Cleanup expired presigned URL uploads
$run('uploads:cleanup-expired')->dailyAt('02:00');

// Security: Daily database backup at 2 AM (compressed)
$run('backup:database --compress')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::alert('Database backup failed!');
    });

// Security: Remove backups older than 7 days at 3 AM
$run('backups:cleanup --keep=7')
    ->dailyAt('03:00')
    ->withoutOverlapping();
