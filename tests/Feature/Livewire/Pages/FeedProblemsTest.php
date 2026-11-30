<?php

use App\Enums\RefreshStatus;
use App\Models\Channel;
use App\Models\ChannelDigest;
use App\Models\RefreshRun;
use App\Models\Video;
use App\Services\YouTube\ShortsCanary;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
});

it('says nothing when everything is fine', function (): void {
    Video::factory()->for(calmChannel())->create();

    Livewire::test('pages::feed')
        ->assertViewHas('problems', [])
        ->assertDontSee('data-feed-problems', escape: false);
});

describe('a channel that is not refreshing', function (): void {
    it('is named after its last few refreshes all failed', function (): void {
        config()->set('calm-tube.health.failed_refreshes', 3);
        $channel = Channel::factory()->create(['title' => 'Broken Bridges', 'last_refreshed_at' => now()->subHours(10)]);
        RefreshRun::factory()->for($channel)->count(3)->create(['status' => RefreshStatus::Failed, 'started_at' => now()->subHours(2)]);

        Livewire::test('pages::feed')
            ->assertSee('Broken Bridges is not refreshing.')
            ->assertSee(route('channels.index'), escape: false);
    });

    it('is not named for fewer failures than that, or for failures before its last success', function (): void {
        config()->set('calm-tube.health.failed_refreshes', 3);
        $channel = Channel::factory()->create(['title' => 'Mostly Fine', 'last_refreshed_at' => now()->subHour()]);
        RefreshRun::factory()->for($channel)->count(5)->create(['status' => RefreshStatus::Failed, 'started_at' => now()->subHours(3)]);
        RefreshRun::factory()->for($channel)->count(2)->create(['status' => RefreshStatus::Failed, 'started_at' => now()->subMinutes(30)]);

        Livewire::test('pages::feed')->assertDontSee('Mostly Fine is not refreshing');
    });

    it('is named when it has not refreshed successfully for days', function (): void {
        config()->set('calm-tube.health.channel_stale_days', 3);
        Channel::factory()->create(['title' => 'Gone Quiet', 'last_refreshed_at' => now()->subDays(4)]);
        Channel::factory()->create(['title' => 'Healthy One', 'last_refreshed_at' => now()->subHour()]);

        Livewire::test('pages::feed')
            ->assertSee('Gone Quiet is not refreshing.')
            ->assertDontSee('Healthy One is not refreshing');
    });

    it('leaves out a disabled channel', function (): void {
        Channel::factory()->disabled()->create(['title' => 'Switched Off', 'last_refreshed_at' => now()->subMonth()]);

        Livewire::test('pages::feed')->assertDontSee('Switched Off');
    });
});

it('says so while the Shorts canary is failing', function (): void {
    Cache::forever(ShortsCanary::FAILURE_KEY, 'the Short abc was taken for an ordinary video');

    Livewire::test('pages::feed')
        ->assertSee('Shorts detection may have stopped working: the Short abc was taken for an ordinary video.');
});

it('says so when today’s quota is used up', function (): void {
    config()->set('calm-tube.quota.daily_limit', 0);

    Livewire::test('pages::feed')->assertSee('quota is used up');
});

it('says so when the model never answered for last week', function (): void {
    $channel = Channel::factory()->pickedWeekly()->create(['title' => 'Weekly Talks']);
    ChannelDigest::factory()->for($channel)->create(['method' => ChannelDigest::METHOD_LENGTH]);

    Livewire::test('pages::feed')
        ->assertSee('The model did not answer, so last week from Weekly Talks was picked by length.');
});

it('keeps the API key warning among the lines', function (): void {
    config()->set('calm-tube.api_key');

    Livewire::test('pages::feed')->assertSee('No YouTube API key set');
});

it('can be dismissed until the problems change', function (): void {
    Channel::factory()->create(['title' => 'Gone Quiet', 'last_refreshed_at' => now()->subWeek()]);

    Livewire::test('pages::feed')
        ->assertSee('Gone Quiet is not refreshing.')
        ->call('dismissProblems')
        ->assertDontSee('Gone Quiet is not refreshing.');

    Cache::forever(ShortsCanary::FAILURE_KEY, 'the Short abc was taken for an ordinary video');

    Livewire::test('pages::feed')
        ->assertSee('Gone Quiet is not refreshing.')
        ->assertSee('Shorts detection may have stopped working');
});
