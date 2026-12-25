<?php

use App\Models\Video;
use App\Services\YouTube\ShortsCanary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('calm-tube.shorts.canary.enabled', true);
    config()->set('calm-tube.shorts.canary.short_video_id', 'knownShort1');
    config()->set('calm-tube.shorts.canary.long_video_id', 'knownLong01');
});

function canary(): ShortsCanary
{
    return app(ShortsCanary::class);
}

/**
 * The probe answering each video: 200 for a Short, a redirect to the watch
 * page otherwise. Every video is public unless listed as private.
 *
 * @param  array<string, int>  $statuses
 * @param  list<string>  $private
 */
function fakeCanaryProbe(array $statuses, array $private = []): void
{
    Http::fake(function (Request $request) use ($statuses, $private) {
        if (str_contains($request->url(), '/oembed')) {
            return Str::contains($request->url(), $private)
                ? Http::response('Forbidden', 403)
                : Http::response(['title' => 'A public video']);
        }

        foreach ($statuses as $videoId => $status) {
            if (str_ends_with($request->url(), '/shorts/'.$videoId)) {
                return Http::response('', $status, $status === 200 ? [] : ['Location' => 'https://www.youtube.com/watch?v='.$videoId]);
            }
        }

        return null;
    });
}

it('stays quiet when the probe answers both known videos correctly', function (): void {
    fakeCanaryProbe(['knownShort1' => 200, 'knownLong01' => 303]);

    expect(canary()->check())->toBeTrue()
        ->and(canary()->failure())->toBeNull()
        ->and(canary()->lastCheckedAt())->not->toBeNull();
});

it('flags a Short taken for an ordinary video', function (): void {
    fakeCanaryProbe(['knownShort1' => 303, 'knownLong01' => 303]);

    expect(canary()->check())->toBeFalse()
        ->and(canary()->failure())->toContain('knownShort1');
});

it('flags an ordinary video taken for a Short', function (): void {
    fakeCanaryProbe(['knownShort1' => 200, 'knownLong01' => 200]);

    expect(canary()->check())->toBeFalse()
        ->and(canary()->failure())->toContain('knownLong01');
});

it('does not blame the probe for a video that has gone private', function (): void {
    // YouTube answers 200 for private and deleted videos, as it does for a Short.
    fakeCanaryProbe(['knownShort1' => 200, 'knownLong01' => 200], private: ['knownLong01']);

    expect(canary()->check())->toBeNull()
        ->and(canary()->failure())->toBeNull();
});

it('asks about the next archived video when the newest has gone private, clearing a false alarm', function (): void {
    config()->set('calm-tube.shorts.canary.long_video_id');
    Cache::forever(ShortsCanary::FAILURE_KEY, 'the ordinary video goneLong001 was taken for a Short');

    Video::factory()->create(['youtube_video_id' => 'goneLong001', 'is_short' => false, 'duration_seconds' => 1800, 'published_at' => now()]);
    Video::factory()->create(['youtube_video_id' => 'liveLong001', 'is_short' => false, 'duration_seconds' => 1800, 'published_at' => now()->subDay()]);

    fakeCanaryProbe(['knownShort1' => 200, 'goneLong001' => 200, 'liveLong001' => 303], private: ['goneLong001']);

    expect(canary()->check())->toBeTrue()
        ->and(canary()->failure())->toBeNull();
});

it('treats a network error as unknown, neither raising nor clearing the alarm', function (): void {
    fakeShortsProbeFailure();

    expect(canary()->check())->toBeNull()
        ->and(canary()->failure())->toBeNull()
        ->and(canary()->lastCheckedAt())->toBeNull();
});

it('keeps a failure through a check that cannot answer, and clears it once one passes', function (): void {
    $answer = 'wrong';

    Http::fake(function (Request $request) use (&$answer) {
        if ($answer === 'offline') {
            return Http::failedConnection();
        }

        if (str_contains($request->url(), '/oembed')) {
            return Http::response(['title' => 'A public video']);
        }

        $isShortUrl = str_ends_with($request->url(), '/shorts/knownShort1');
        $status = ($answer === 'right' && $isShortUrl) ? 200 : 303;

        return Http::response('', $status, $status === 200 ? [] : ['Location' => 'https://www.youtube.com/watch?v=x']);
    });

    canary()->check();
    expect(canary()->failure())->not->toBeNull();

    $answer = 'offline';
    canary()->check();
    expect(canary()->failure())->not->toBeNull();

    $answer = 'right';
    canary()->check();
    expect(canary()->failure())->toBeNull();
});

it('checks at most once a day', function (): void {
    fakeCanaryProbe(['knownShort1' => 200, 'knownLong01' => 303]);

    canary()->checkIfDue();
    canary()->checkIfDue();
    Http::assertSentCount(2);

    $this->travel(25)->hours();
    canary()->checkIfDue();
    Http::assertSentCount(4);
});

it('does nothing when turned off', function (): void {
    config()->set('calm-tube.shorts.canary.enabled', false);

    canary()->checkIfDue();

    Http::assertNothingSent();
});

it('takes its known videos from the archive when none are configured', function (): void {
    config()->set('calm-tube.shorts.canary.short_video_id');
    config()->set('calm-tube.shorts.canary.long_video_id');

    // Only the probe can have called a two-minute video a Short.
    Video::factory()->create(['youtube_video_id' => 'archShort01', 'is_short' => true, 'duration_seconds' => 120]);
    Video::factory()->create(['youtube_video_id' => 'tooShort001', 'is_short' => true, 'duration_seconds' => 40, 'published_at' => now()]);
    Video::factory()->create(['youtube_video_id' => 'archLong001', 'is_short' => false, 'duration_seconds' => 1800]);

    fakeCanaryProbe(['archShort01' => 200, 'archLong001' => 303]);

    expect(canary()->check())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/shorts/archShort01'));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/shorts/tooShort001'));
});

it('runs on a refresh of every channel', function (): void {
    fakeCanaryProbe(['knownShort1' => 200, 'knownLong01' => 303]);

    $this->artisan('calm:refresh')->assertSuccessful();

    Http::assertSentCount(2);
});
