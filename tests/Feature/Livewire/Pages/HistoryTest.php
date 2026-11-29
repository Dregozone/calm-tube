<?php

use App\Models\Channel;
use App\Models\Video;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
    $this->channel = calmChannel();
});

it('is reachable from the navigation', function (): void {
    $this->get(route('history'))->assertOk();

    $this->get(route('feed'))->assertSee(route('history'), escape: false);
});

it('lists watched videos, most recently watched first, and nothing unwatched', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Watched first', 'watched_at' => '2026-11-01 10:00:00', 'published_at' => '2026-10-30 10:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'Watched last', 'watched_at' => '2026-11-03 10:00:00', 'published_at' => '2026-01-01 10:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'Not watched yet', 'watched_at' => null]);

    Livewire::test('pages::history')
        ->assertSeeInOrder(['Watched last', 'Watched first'])
        ->assertDontSee('Not watched yet');
});

it('groups them by the day you watched them', function (): void {
    $this->travelTo('2026-11-26 15:00:00');
    Video::factory()->for($this->channel)->create(['title' => 'This afternoon', 'watched_at' => '2026-11-26 14:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'Last night', 'watched_at' => '2026-11-25 22:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'Earlier on', 'watched_at' => '2026-11-24 09:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'Last year', 'watched_at' => '2025-11-24 09:00:00']);

    Livewire::test('pages::history')->assertSeeInOrder([
        'Today', 'This afternoon',
        'Yesterday', 'Last night',
        'Tuesday 24 Nov', 'Earlier on',
        'Monday 24 Nov 2025', 'Last year',
    ]);
});

it('includes videos from channels you no longer follow', function (): void {
    Video::factory()->for(Channel::factory()->disabled())->watched()->create(['title' => 'From a channel I dropped']);

    Livewire::test('pages::history')->assertSee('From a channel I dropped');
});

it('lets you un-watch a video marked by mistake, which then leaves the list', function (): void {
    $video = Video::factory()->for($this->channel)->watched()->create(['title' => 'Marked by mistake']);

    Livewire::test('video-card', ['video' => $video])
        ->call('toggleWatched')
        ->assertDispatched('video-unwatched');

    expect($video->fresh()->watched_at)->toBeNull();

    Livewire::test('pages::history')
        ->dispatch('video-unwatched')
        ->assertDontSee('Marked by mistake');
});

it('suggests nothing', function (): void {
    Video::factory()->for($this->channel)->watched()->create();

    Livewire::test('pages::history')
        ->assertDontSee('Watch again')
        ->assertDontSee('More from');
});

describe('the monthly look back', function (): void {
    it('adds up each month on its own side of the boundary', function (): void {
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-10-31 23:30:00', 'duration_seconds' => 3600]);
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-11-01 00:10:00', 'duration_seconds' => 600]);
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-11-15 12:00:00', 'duration_seconds' => 4500]);

        Livewire::test('pages::history', ['view' => 'months'])
            ->assertViewHas('months', fn (array $months): bool => $months[0]['label'] === 'November 2026'
                && $months[0]['count'] === 2
                && $months[0]['total'] === '1 h 25 min'
                && $months[1]['label'] === 'October 2026'
                && $months[1]['count'] === 1
                && $months[1]['total'] === '1 h 0 min');
    });

    it('counts a month in the app timezone', function (): void {
        config()->set('app.timezone', 'Pacific/Auckland');

        // Noon on 31 October in UTC is already 1 November in Auckland.
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-10-31 12:00:00', 'duration_seconds' => 600]);

        Livewire::test('pages::history', ['view' => 'months'])
            ->assertViewHas('months', fn (array $months): bool => count($months) === 1 && $months[0]['label'] === 'November 2026');
    });

    it('names the channels watched most', function (): void {
        $other = Channel::factory()->create(['title' => 'Applied Science']);
        Video::factory()->for($this->channel)->count(3)->create(['watched_at' => '2026-11-02 10:00:00']);
        Video::factory()->for($other)->create(['watched_at' => '2026-11-03 10:00:00']);

        Livewire::test('pages::history', ['view' => 'months'])
            ->assertSeeInOrder([CALM_CHANNEL_TITLE.' (3)', 'Applied Science (1)']);
    });

    it('describes, and never compares or encourages', function (): void {
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-11-02 10:00:00']);
        Video::factory()->for($this->channel)->create(['watched_at' => '2026-10-02 10:00:00']);

        Livewire::test('pages::history', ['view' => 'months'])
            ->assertDontSee('streak')
            ->assertDontSee('last month')
            ->assertDontSee('goal')
            ->assertDontSee('Keep it up');
    });
});
