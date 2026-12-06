<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Refreshing
|--------------------------------------------------------------------------
|
| Only runs while `php artisan schedule:work` is running, which on a local
| machine is usually not. The manual refresh buttons in the UI are the path
| that always works.
|
*/

Schedule::command('calm:refresh', ['--scheduled'])
    ->hourly()
    ->withoutOverlapping();

/*
 * Picks up anything the API could not answer for earlier, and re-checks
 * streams that may since have finished, so a missing key or an exhausted
 * quota heals itself.
 */
Schedule::command('calm:enrich')
    ->dailyAt('04:00')
    ->withoutOverlapping();

/*
 * Retries images that failed to download, so a dropped connection does not
 * leave one card hotlinking from YouTube forever.
 */
Schedule::command('calm:archive')
    ->dailyAt('04:30')
    ->withoutOverlapping();

/*
 * Once a day is plenty for a reading list. Opening the videos page also
 * refreshes a copy older than a day, and its Refresh button always works.
 */
Schedule::command('calm:reading-list')
    ->dailyAt('05:30')
    ->withoutOverlapping();

/*
 * The only scheduled deletion in the app, and it touches nothing you archived:
 * refresh runs are a record of what the app did, not of what you follow.
 */
Schedule::command('calm:prune-runs')
    ->weeklyOn(1, '05:00')
    ->withoutOverlapping();

/*
 * The emailed backup, read back and checked before it is sent. Sunday at a
 * quiet hour, away from the other jobs and from the refresh on the hour.
 * Skipped without a recipient, so an app with no backup configured still
 * runs its schedule cleanly.
 */
Schedule::command('backup:email-db', ['--verify'])
    ->weeklyOn(0, '03:20')
    ->when(fn (): bool => filled(config('backup.mail.recipient')))
    ->withoutOverlapping();
