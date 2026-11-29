<?php

use App\Models\Channel;
use App\Models\Video;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
    $this->travelTo('2026-11-29 12:00:00');
});

/**
 * Followed for a year, so the window's edge is the only thing being tested.
 */
function longFollowed(string $title): Channel
{
    return Channel::factory()->create(['title' => $title, 'created_at' => now()->subYear()]);
}

function dormantIds(): array
{
    return Channel::query()->dormant(now()->subDays(90))->pluck('title')->all();
}

it('lists a channel that kept publishing while you watched none of it', function (): void {
    $channel = longFollowed('Drifted Away');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(200), 'watched_at' => now()->subDays(150)]);

    expect(dormantIds())->toBe(['Drifted Away']);

    Livewire::test('pages::channels.index')
        ->assertSee('Nothing watched from these in 90 days')
        ->assertSee('Drifted Away');
});

it('leaves out a channel you watched something from recently', function (): void {
    $channel = longFollowed('Still Loved');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(100), 'watched_at' => now()->subDays(5)]);

    expect(dormantIds())->toBe([]);
});

it('leaves out a channel that published nothing in the window', function (): void {
    $channel = longFollowed('Just Quiet');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(120)]);

    expect(dormantIds())->toBe([]);

    Livewire::test('pages::channels.index')->assertDontSee('Nothing watched from these');
});

it('does not count a Short or a hidden video as publishing', function (): void {
    $channel = longFollowed('Shorts Only');
    Video::factory()->for($channel)->short()->create(['published_at' => now()->subDays(3)]);
    Video::factory()->for($channel)->hidden()->create(['published_at' => now()->subDays(3)]);

    expect(dormantIds())->toBe([]);
});

it('gives a newly added channel a whole window first', function (): void {
    $channel = Channel::factory()->create(['title' => 'Just Added', 'created_at' => now()->subDays(20)]);
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(3)]);

    expect(dormantIds())->toBe([]);
});

it('leaves out channels that are already disabled', function (): void {
    $channel = longFollowed('Already Off');
    $channel->forceFill(['is_enabled' => false])->save();
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(3)]);

    expect(dormantIds())->toBe([]);
});

it('takes the window from config', function (): void {
    config()->set('calm-tube.channels.dormant_after_days', 30);
    $channel = longFollowed('Short Window');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(3)]);
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(60), 'watched_at' => now()->subDays(45)]);

    Livewire::test('pages::channels.index')
        ->assertSee('Nothing watched from these in 30 days')
        ->assertSee('Short Window');
});

it('disables a channel from the list', function (): void {
    $channel = longFollowed('Drifted Away');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);

    Livewire::test('pages::channels.index')->call('toggleEnabled', $channel->id);

    expect($channel->fresh()->is_enabled)->toBeFalse()
        ->and(dormantIds())->toBe([]);
});

describe('keeping a channel', function (): void {
    it('stops listing it', function (): void {
        $channel = longFollowed('Kept On Purpose');
        Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);

        Livewire::test('pages::channels.index')
            ->call('keep', $channel->id)
            ->assertDontSee('Nothing watched from these');

        expect($channel->fresh()->dormant_kept_at)->not->toBeNull();
    });

    it('asks again once a whole window has passed with nothing watched', function (): void {
        $channel = longFollowed('Kept On Purpose');
        $channel->forceFill(['dormant_kept_at' => now()])->save();

        $this->travel(91)->days();
        Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);

        expect(dormantIds())->toBe(['Kept On Purpose']);
    });
});

it('never shows the list on the feed', function (): void {
    $channel = longFollowed('Drifted Away');
    Video::factory()->for($channel)->create(['published_at' => now()->subDays(10)]);

    Livewire::test('pages::feed')->assertDontSee('Nothing watched from these');
});
