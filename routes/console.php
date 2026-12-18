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
| Every lock below expires (in minutes) rather than after the default day,
| so a run cut off part-way (an instance put to sleep on Laravel Cloud, say)
| can't hold that job back until tomorrow.
|
*/

Schedule::command('calm:refresh', ['--scheduled'])
    ->hourly()
    ->withoutOverlapping(55);

/*
 * The nightly jobs all start at 03:00, one after another in this order, so
 * the app and its database wake once a night for all of them (and at the
 * same time as the other apps' nightly jobs, where they share a database).
 */

/*
 * Picks up anything the API could not answer for earlier, and re-checks
 * streams that may since have finished, so a missing key or an exhausted
 * quota heals itself.
 */
Schedule::command('calm:enrich')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);

/*
 * Retries images that failed to download, so a dropped connection does not
 * leave one card hotlinking from YouTube forever.
 */
Schedule::command('calm:archive')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);

/*
 * Once a day is plenty for a reading list. Opening the videos page also
 * refreshes a copy older than a day, and its Refresh button always works.
 */
Schedule::command('calm:reading-list')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);

/*
 * The only scheduled deletion in the app, and it touches nothing you archived:
 * refresh runs are a record of what the app did, not of what you follow.
 */
Schedule::command('calm:prune-runs')
    ->weeklyOn(1, '03:00')
    ->withoutOverlapping(60);

/*
 * The emailed backup, read back and checked before it is sent. Sunday, last
 * in the 03:00 run, so it backs up after the night's jobs have finished.
 * Skipped without a recipient, so an app with no backup configured still
 * runs its schedule cleanly.
 */
Schedule::command('backup:email-db', ['--verify'])
    ->weeklyOn(0, '03:00')
    ->when(fn (): bool => filled(config('backup.mail.recipient')))
    ->withoutOverlapping(60);
