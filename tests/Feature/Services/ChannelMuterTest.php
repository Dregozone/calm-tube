<?php

use App\Models\Channel;
use App\Models\Video;
use App\Services\ChannelMuter;
use App\Services\ChannelSampler;
use Livewire\Livewire;

function muter(): ChannelMuter
{
    return app(ChannelMuter::class);
}

it('mutes a video with a muted word anywhere in its title, in any case', function (string $title): void {
    $channel = Channel::factory()->create(['muted_words' => ['reacts', 'Podcast Clip']]);
    $video = Video::factory()->for($channel)->create(['title' => $title]);

    muter()->apply($channel);

    expect($video->fresh()->isMuted())->toBeTrue()
        ->and(Video::inFeed()->count())->toBe(0)
        ->and(Video::viewable()->count())->toBe(1);
})->with([
    'lower case' => ['He reacts to the bridge'],
    'upper case' => ['REACTS: the bridge'],
    'inside a word' => ['Overreacts again'],
    'a phrase' => ['Footings (podcast clip)'],
]);

it('leaves alone a title without one', function (): void {
    $channel = Channel::factory()->create(['muted_words' => ['reacts']]);
    $video = Video::factory()->for($channel)->create(['title' => 'How arch bridges work']);

    muter()->apply($channel);

    expect($video->fresh()->isMuted())->toBeFalse();
});

it('never mutes a video you have watched or started', function (string $state): void {
    $channel = Channel::factory()->create(['muted_words' => ['reacts']]);
    $video = Video::factory()->for($channel)->{$state}()->create(['title' => 'He reacts']);

    muter()->apply($channel);

    expect($video->fresh()->isMuted())->toBeFalse();
})->with(['watched', 'partlyWatched']);

it('brings a video back when its word is taken off the list', function (): void {
    $channel = Channel::factory()->create(['muted_words' => ['reacts']]);
    $video = Video::factory()->for($channel)->create(['title' => 'He reacts']);
    muter()->apply($channel);

    $channel->forceFill(['muted_words' => null])->save();
    muter()->apply($channel);

    expect($video->fresh()->isMuted())->toBeFalse()
        ->and(Video::inFeed()->pluck('id')->all())->toBe([$video->id]);
});

it('mutes new videos as a refresh stores them', function (): void {
    $channel = Channel::factory()->create(['muted_words' => ['LIVE']]);
    $videos = collect([
        Video::factory()->for($channel)->create(['title' => 'Live from the workshop']),
        Video::factory()->for($channel)->create(['title' => 'Soldering basics']),
    ]);

    app(ChannelSampler::class)->applyTo($channel, $videos);

    expect(Video::muted()->pluck('title')->all())->toBe(['Live from the workshop']);
});

it('keeps muted videos from taking a place under a sample limit', function (): void {
    $channel = Channel::factory()->sampled(1)->create(['muted_words' => ['reacts']]);
    $muted = Video::factory()->for($channel)->create(['title' => 'He reacts', 'duration_seconds' => 3600, 'published_at' => '2026-09-22 10:00:00']);
    $kept = Video::factory()->for($channel)->create(['title' => 'The real one', 'duration_seconds' => 600, 'published_at' => '2026-09-22 11:00:00']);

    app(ChannelSampler::class)->applyTo($channel, collect([$muted, $kept]));

    expect(Video::inFeed()->pluck('id')->all())->toBe([$kept->id])
        ->and($muted->fresh()->isMuted())->toBeTrue()
        ->and($muted->fresh()->isSetAside())->toBeFalse();
});

describe('in the channel editor', function (): void {
    beforeEach(function (): void {
        $this->actingAs(calmUser());
    });

    it('saves one word a line, trimmed, and applies them to what is already here', function (): void {
        $channel = calmChannel();
        $video = Video::factory()->for($channel)->create(['title' => 'Podcast clip: footings']);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->set('mutedWords', "  podcast clip \n\nreacts\nreacts")
            ->call('save')
            ->assertHasNoErrors();

        expect($channel->fresh()->muted_words)->toBe(['podcast clip', 'reacts'])
            ->and($video->fresh()->isMuted())->toBeTrue();
    });

    it('shows the words when it opens', function (): void {
        $channel = calmChannel(['muted_words' => ['reacts', 'LIVE']]);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->assertSet('mutedWords', "reacts\nlive");
    });

    it('restores everything when the list is emptied', function (): void {
        $channel = calmChannel(['muted_words' => ['reacts']]);
        $video = Video::factory()->for($channel)->muted()->create(['title' => 'He reacts']);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->set('mutedWords', '')
            ->call('save');

        expect($channel->fresh()->muted_words)->toBeNull()
            ->and($video->fresh()->isMuted())->toBeFalse();
    });
});

it('keeps muted videos on the channel page under their own tab', function (): void {
    $this->actingAs(calmUser());
    $channel = calmChannel();
    $muted = Video::factory()->for($channel)->muted()->create(['title' => 'He reacts']);
    Video::factory()->for($channel)->create(['title' => 'The real one']);

    Livewire::test('pages::channels.show', ['channel' => $channel])
        ->assertSee('Muted')
        ->set('filter', 'muted')
        ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$muted->id]);
});

it('says on the feed what it set aside this week', function (): void {
    $this->actingAs(calmUser());
    $channel = calmChannel();
    Video::factory()->for($channel)->muted()->create(['published_at' => now()]);
    Video::factory()->for($channel)->create();

    Livewire::test('pages::feed')
        ->assertSee('Muted words set aside 1 video published this week.');
});

it('marks a muted video as muted on its card', function (): void {
    $this->actingAs(calmUser());
    $video = Video::factory()->for(calmChannel())->muted()->create();

    Livewire::test('video-card', ['video' => $video])->assertSee('· muted');
});
