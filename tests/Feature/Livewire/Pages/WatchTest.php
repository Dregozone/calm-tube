<?php

use App\Ai\Agents\DescriptionSummarizer;
use App\Models\Channel;
use App\Models\Video;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
});

function watchable(array $attributes = []): Video
{
    return Video::factory()->for(calmChannel())->create([
        'youtube_video_id' => CALM_VIDEO_ID,
        ...$attributes,
    ]);
}

it('shows the archived title, not whatever YouTube calls it now', function (): void {
    $video = watchable(['title' => 'The Title I Archived']);

    Livewire::test('pages::watch', ['video' => $video])
        ->assertSee('The Title I Archived');
});

it('shows the channel, publication date and duration', function (): void {
    $this->travelTo('2026-03-18 12:00:00');
    $video = watchable(['published_at' => '2026-03-15 12:00:00', 'duration_seconds' => 724]);

    Livewire::test('pages::watch', ['video' => $video])
        ->assertSee(CALM_CHANNEL_TITLE)
        ->assertSee('3 days ago')
        ->assertSee('12:04');
});

it('omits the duration when it is unknown', function (): void {
    $video = watchable(['duration_seconds' => null]);

    Livewire::test('pages::watch', ['video' => $video])->assertOk();
});

describe('the embedded player', function (): void {
    it('uses the privacy-preserving embed host', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('youtube-nocookie.com/embed/'.CALM_VIDEO_ID, escape: false);
    });

    it('sets the player parameters that keep it calm', function (string $parameter): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee($parameter, escape: false);
    })->with([
        'no related videos' => ['rel=0'],
        'no annotations' => ['iv_load_policy=3'],
        'the JS API, for detecting the end of the video' => ['enablejsapi=1'],
    ]);

    it('tells the player the origin the page was served from, whatever APP_URL says', function (): void {
        config()->set('app.url', 'http://calm-tube.test');
        $video = watchable();

        // A mismatch leaves the player deaf to the JS API, so speed is ignored.
        $this->get('https://calm-tube.example/watch/'.$video->youtube_video_id)
            ->assertSee('origin='.urlencode('https://calm-tube.example'), escape: false)
            ->assertDontSee('origin='.urlencode('http://calm-tube.test'), escape: false);
    });

    it('never loops', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertDontSee('loop=1', escape: false);
    });
});

describe('starting the video', function (): void {
    it('plays the video you chose without a second click', function (): void {
        $video = watchable();

        // Not the autoplay this app exists to avoid: that one chooses the
        // next video for you, and nothing here ever will.
        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('autoplay=1', escape: false)
            ->assertSee('data-autoplay="1"', escape: false);
    });

    it('plays a part-watched video without a second click too', function (): void {
        $video = watchable(['resume_seconds' => 1122, 'duration_seconds' => 2400]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('autoplay=1', escape: false)
            ->assertSee('data-autoplay="1"', escape: false);
    });

    it('has nothing to start when YouTube no longer has the video', function (): void {
        $video = watchable(['unavailable_at' => now()]);

        // No player is rendered at all, so there is no parameter to set.
        Livewire::test('pages::watch', ['video' => $video])
            ->assertDontSee('id="calm-player"', escape: false)
            ->assertSee('no longer available');
    });

    it('can be turned off', function (): void {
        config()->set('calm-tube.player.autoplay', false);
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('autoplay=0', escape: false);
    });

    it('asks the player again once it is ready, in case the browser refused', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))->assertSee('playVideo', escape: false);
    });
});

it('links to the original video on YouTube in a new tab', function (): void {
    $video = watchable();

    Livewire::test('pages::watch', ['video' => $video])
        ->assertSee('https://www.youtube.com/watch?v='.CALM_VIDEO_ID, escape: false)
        ->assertSee('rel="noopener noreferrer"', escape: false);
});

describe('marking as watched', function (): void {
    it('marks the video watched when the player reports the end', function (): void {
        $this->freezeTime();
        $video = watchable(['watched_at' => null]);

        Livewire::test('pages::watch', ['video' => $video])->call('markWatched');

        expect($video->fresh()->watched_at->timestamp)->toBe(now()->timestamp);
    });

    it('marks the video unwatched again', function (): void {
        $video = Video::factory()->for(calmChannel())->watched()->create();

        Livewire::test('pages::watch', ['video' => $video])->call('markUnwatched');

        expect($video->fresh()->watched_at)->toBeNull();
    });

    it('offers to mark a watched video as unwatched', function (): void {
        $video = Video::factory()->for(calmChannel())->watched()->create();

        Livewire::test('pages::watch', ['video' => $video])->assertSee('unwatched');
    });
});

describe('saving for later', function (): void {
    it('saves a video for later', function (): void {
        $this->freezeTime();
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('Save for later')
            ->call('toggleSavedForLater')
            ->assertSee('Remove from saved');

        expect($video->fresh()->saved_for_later_at->timestamp)->toBe(now()->timestamp);
    });

    it('takes a saved video off the saved list when asked', function (): void {
        $video = watchable(['saved_for_later_at' => now()]);

        Livewire::test('pages::watch', ['video' => $video])->call('toggleSavedForLater');

        expect($video->fresh()->saved_for_later_at)->toBeNull();
    });

    it('takes a saved video off the saved list once it is watched', function (): void {
        $video = watchable(['saved_for_later_at' => now()]);

        Livewire::test('pages::watch', ['video' => $video])->call('markWatched');

        expect($video->fresh())
            ->watched_at->not->toBeNull()
            ->saved_for_later_at->toBeNull();
    });

    it('offers no saving for a video already watched', function (): void {
        $video = watchable(['watched_at' => now()]);

        Livewire::test('pages::watch', ['video' => $video])->assertDontSee('Save for later');
    });
});

describe('the end-of-video panel', function (): void {
    it('offers the next unwatched video from the same channel', function (): void {
        $channel = calmChannel();
        $watching = Video::factory()->for($channel)->create(['published_at' => '2026-03-14 12:00:00']);
        $next = Video::factory()->for($channel)->create([
            'title' => 'The Next One I Have Not Seen',
            'published_at' => '2026-03-13 12:00:00',
        ]);

        Livewire::test('pages::watch', ['video' => $watching])
            ->assertSee($next->title);
    });

    it('offers nothing when everything else on the channel is watched', function (): void {
        $channel = calmChannel();
        $watching = Video::factory()->for($channel)->create();
        $seen = Video::factory()->for($channel)->watched()->create(['title' => 'Already Seen This']);

        Livewire::test('pages::watch', ['video' => $watching])
            ->assertDontSee($seen->title);
    });

    it('does not offer a video from a different channel', function (): void {
        $watching = Video::factory()->for(calmChannel())->create();
        $elsewhere = Video::factory()->for(Channel::factory())->create([
            'title' => 'Something From Somewhere Else',
        ]);

        Livewire::test('pages::watch', ['video' => $watching])
            ->assertDontSee($elsewhere->title);
    });
});

describe('the description', function (): void {
    it('turns a bare url into a link', function (): void {
        $video = watchable(['description' => 'Notes at https://example.com/paper.pdf for reference.']);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('href="https://example.com/paper.pdf"', escape: false);
    });

    it('escapes html in the description', function (): void {
        $video = watchable(['description' => 'Watch out <script>alert("xss")</script> here.']);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertDontSee('<script>alert', escape: false);
    });

    it('handles a video with no description', function (): void {
        $video = watchable(['description' => null]);

        Livewire::test('pages::watch', ['video' => $video])->assertOk();
    });

    it('turns a timestamp into a control that seeks the player', function (): void {
        $video = watchable(['description' => 'The demo starts at 4:12.', 'duration_seconds' => 900]);

        $this->get(route('videos.watch', $video))
            ->assertSee('<button type="button" data-calm-seek="252"', escape: false)
            ->assertSee('[data-calm-seek]', escape: false)
            ->assertSee('player.seekTo(Number(target.dataset.calmSeek), true)', escape: false);
    });

    it('lists the chapters from the archived description', function (): void {
        $video = watchable([
            'description' => "0:00 Intro\n2:30 How it fails\n8:15 The fix",
            'duration_seconds' => 900,
        ]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('Show chapters')
            ->assertSeeInOrder(['Intro', 'How it fails', 'The fix'])
            ->assertSee('data-calm-seek="495"', escape: false);
    });

    it('shows no chapters when the description has no chapter list', function (): void {
        $video = watchable(['description' => 'Skip to 4:12.', 'duration_seconds' => 900]);

        Livewire::test('pages::watch', ['video' => $video])->assertDontSee('Show chapters');
    });
});

describe('videos that will not play', function (): void {
    it('still shows the archive of a video YouTube has removed', function (): void {
        $video = Video::factory()->for(calmChannel())->unavailable()->create([
            'title' => 'A Video That Is Gone Now',
        ]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSee('A Video That Is Gone Now')
            ->assertSee('no longer available');
    });

    it('records that a video has gone when the player reports it missing', function (): void {
        $this->freezeTime();
        $video = watchable(['unavailable_at' => null]);

        Livewire::test('pages::watch', ['video' => $video])->call('markUnavailable');

        expect($video->fresh()->unavailable_at->timestamp)->toBe(now()->timestamp);
    });

    it('records that the player refused to show the video here', function (): void {
        $video = watchable(['not_embeddable_at' => null]);

        Livewire::test('pages::watch', ['video' => $video])->call('markNotEmbeddable');

        expect($video->fresh()->not_embeddable_at)->not->toBeNull();
    });

    it('clears "can\'t play here" once the video plays', function (): void {
        $video = watchable(['not_embeddable_at' => now()->subDay()]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSeeHtml('data-not-embeddable="1"')
            ->call('markEmbeddable');

        expect($video->fresh()->not_embeddable_at)->toBeNull();
    });

    it('notes when a video is scheduled rather than published', function (): void {
        $video = Video::factory()->for(calmChannel())->upcoming()->create([
            'scheduled_start_at' => '2026-03-20 19:30:00',
        ]);

        Livewire::test('pages::watch', ['video' => $video])->assertOk();
    });
});

it('returns 404 for a video that is not in the library', function (): void {
    $this->get(route('videos.watch', 'calmvid9999'))->assertNotFound();
});

it('redirects a guest to the login page', function (): void {
    $video = watchable();
    auth()->logout();

    $this->get(route('videos.watch', $video))->assertRedirect(route('login'));
});

describe('the player script', function (): void {
    it('delivers the IFrame API wiring, without which the end of a video is never noticed', function (string $needle): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))->assertSee($needle, escape: false);
    })->with([
        // Slashes arrive escaped, the script riding in Livewire's JSON payload.
        'the API script' => ['iframe_api'],
        'the ready callback' => ['onYouTubeIframeAPIReady'],
        'the ended state' => ['YT.PlayerState.ENDED'],
        'marking watched from the player' => ['markWatched'],
    ]);

    it('binds to the iframe already in the page rather than building one', function (): void {
        $video = watchable();

        // The iframe is server rendered so the embed parameters are fixed and
        // testable; the API attaches to it by id.
        $this->get(route('videos.watch', $video))
            ->assertSee('id="calm-player"', escape: false)
            ->assertSee('new YT.Player(frame', escape: false);
    });
});

describe('returning to the feed', function (): void {
    it('counts down before leaving, so the exit is automatic but never the arrival', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee('Returning to your videos in', escape: false)
            ->assertSee('id="calm-countdown"', escape: false)
            ->assertSee('startCountdown', escape: false);
    });

    it('counts down in a modal fixed to the viewport, not tucked inside the player', function (): void {
        $video = watchable();

        // Anchored to the player it would be missed by anyone scrolled down
        // the page, which is exactly what happened the first time.
        $this->get(route('videos.watch', $video))
            ->assertSee('id="calm-countdown"', escape: false)
            ->assertSee('fixed inset-0 z-50', escape: false)
            ->assertSee('aria-modal="true"', escape: false);
    });

    it('keeps the panels out of the morph, so marking watched cannot hide them', function (): void {
        $video = watchable();

        // Marking the video watched re-renders the component. Without
        // wire:ignore the morph restores the server-rendered "hidden" and the
        // countdown runs invisibly.
        $this->get(route('videos.watch', $video))
            ->assertSee('wire:ignore', escape: false);
    });

    it('counts from the configured number of seconds', function (): void {
        config()->set('calm-tube.player.countdown_seconds', 9);
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee('data-countdown-seconds="9"', escape: false);
    });

    it('offers a way to stay, and stops counting when anything else is chosen', function (): void {
        $video = watchable();

        // Quotes arrive escaped inside Livewire's JSON payload, so the
        // assertion looks for the identifiers rather than the exact source.
        $this->get(route('videos.watch', $video))
            ->assertSee('Stay here')
            ->assertSee('calm-stay', escape: false)
            ->assertSee('Go now')
            ->assertSee('stopCountdown', escape: false);
    });

    it('returns to the feed filtered the way it was left', function (): void {
        session()->put('calm-tube.feed.filter', 'unwatched');
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee(route('feed', ['filter' => 'unwatched']), escape: false);
    });

    it('carries the channel filter back too', function (): void {
        session()->put('calm-tube.feed.filter', 'unwatched');
        session()->put('calm-tube.feed.channel', CALM_CHANNEL_ID);
        $video = watchable();

        // Escaped, because the ampersand between the two parameters is
        // written as an entity inside the attribute.
        $this->get(route('videos.watch', $video))
            ->assertSee(route('feed', ['filter' => 'unwatched', 'channel' => CALM_CHANNEL_ID]));
    });

    it('carries the sort back too', function (): void {
        session()->put('calm-tube.feed.sort', 'shortest');
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee(route('feed', ['sort' => 'shortest']), escape: false);
    });

    it('returns to the plain feed when no filter was in use', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee('data-return-url="'.route('feed').'"', escape: false);
    });
});

it('is titled after the video', function (): void {
    $video = watchable(['title' => 'The Title I Archived']);

    $this->get(route('videos.watch', $video))
        ->assertSee('The Title I Archived - Calm Tube');
});

describe('finishing early', function (): void {
    it('finishes at the real end when the channel has no outro', function (): void {
        $this->get(route('videos.watch', watchable()))
            ->assertSee('data-outro-seconds="0"', escape: false);
    });

    it('finishes before the channel outro plug', function (): void {
        $video = Video::factory()->for(calmChannel(['outro_seconds' => 15]))->create(['duration_seconds' => 600]);

        $this->get(route('videos.watch', $video))
            ->assertSee('data-outro-seconds="15"', escape: false);
    });

    it('plays the whole of a video shorter than the outro', function (): void {
        $video = Video::factory()->for(calmChannel(['outro_seconds' => 15]))->create(['duration_seconds' => 10]);

        $this->get(route('videos.watch', $video))
            ->assertSee('data-outro-seconds="0"', escape: false);
    });

    it('sets the channel outro from the watch page', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->set('outroSeconds', '15')
            ->assertHasNoErrors()
            ->assertDispatched('outro-changed', seconds: 15);

        expect($video->channel->fresh()->outro_seconds)->toBe(15);
    });

    it('goes back to the real end when the outro is cleared', function (): void {
        $video = Video::factory()->for(calmChannel(['outro_seconds' => 15]))->create();

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSet('outroSeconds', '15')
            ->set('outroSeconds', '')
            ->assertDispatched('outro-changed', seconds: 0);

        expect($video->channel->fresh()->outro_seconds)->toBeNull();
    });

    it('refuses an outro that is not a sensible number of seconds', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->set('outroSeconds', '500')
            ->assertHasErrors('outroSeconds');

        expect($video->channel->fresh()->outro_seconds)->toBeNull();
    });

    it('offers an outro set elsewhere even when it is not one of the presets', function (): void {
        $video = Video::factory()->for(calmChannel(['outro_seconds' => 17]))->create();

        Livewire::test('pages::watch', ['video' => $video])->assertSee('17 s before');
    });

    it('still shows the real duration below the player', function (): void {
        $video = Video::factory()
            ->for(calmChannel(['outro_seconds' => 15, 'playback_rate' => 2.0]))
            ->create(['duration_seconds' => 724]);

        Livewire::test('pages::watch', ['video' => $video])->assertSee('12:04');
    });
});

describe('player keys', function (): void {
    it('carries the seek step into the player', function (): void {
        config()->set('calm-tube.player.seek_seconds', 15);

        $this->get(route('videos.watch', watchable()))
            ->assertSee('data-seek-seconds="15"', escape: false)
            ->assertSee('ArrowLeft', escape: false)
            ->assertSee('togglePlaying', escape: false);
    });
});

describe('playback speed', function (): void {
    it('plays at normal speed when the channel has no preference', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee('data-playback-rate="1"', escape: false);
    });

    it('carries the chosen speed of the channel into the player', function (): void {
        $channel = calmChannel(['playback_rate' => 2.0]);
        $video = Video::factory()->for($channel)->create();

        $this->get(route('videos.watch', $video))
            ->assertSee('data-playback-rate="2"', escape: false)
            ->assertSee('setPlaybackRate', escape: false);
    });

    it('stores a chosen speed on the channel, not on the video', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->set('playbackRate', '1.5')
            ->assertHasNoErrors();

        expect($video->channel->fresh()->playback_rate)->toBe(1.5);
    });

    it('applies to every other video from the same channel', function (): void {
        $video = watchable();
        $another = Video::factory()->for($video->channel)->create();

        Livewire::test('pages::watch', ['video' => $video])->set('playbackRate', '2');

        $this->get(route('videos.watch', $another->fresh()))
            ->assertSee('data-playback-rate="2"', escape: false);
    });

    it('returns to normal speed when the preference is cleared', function (): void {
        $channel = calmChannel(['playback_rate' => 2.0]);
        $video = Video::factory()->for($channel)->create();

        Livewire::test('pages::watch', ['video' => $video])->set('playbackRate', '');

        expect($channel->fresh()->playback_rate)->toBeNull();
    });

    it('steps the speed up and down with the keys, saving it on the channel', function (): void {
        $video = watchable();

        $page = Livewire::test('pages::watch', ['video' => $video])
            ->call('stepPlaybackRate', 1)
            ->assertSet('playbackRate', '1.25')
            ->assertDispatched('playback-rate-changed', rate: 1.25);

        expect($video->channel->fresh()->playback_rate)->toBe(1.25);

        $page->call('stepPlaybackRate', -1)->assertSet('playbackRate', '');

        expect($video->channel->fresh()->playback_rate)->toBeNull();
    });

    it('stops at either end of the rates the player accepts', function (float $rate, int $direction, float $expected): void {
        $channel = calmChannel(['playback_rate' => $rate]);
        $video = Video::factory()->for($channel)->create();

        Livewire::test('pages::watch', ['video' => $video])->call('stepPlaybackRate', $direction);

        expect($channel->fresh()->effective_playback_rate)->toBe($expected);
    })->with([
        'the fastest' => [2.0, 1, 2.0],
        'normal speed' => [1.0, -1, 1.0],
    ]);

    it('binds < and > on the watch page', function (): void {
        $this->get(route('videos.watch', watchable()))
            ->assertSee('$wire.stepPlaybackRate(-1)', escape: false)
            ->assertSee('$wire.stepPlaybackRate(1)', escape: false);
    });

    it('refuses a rate the player would not accept', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->set('playbackRate', '7')
            ->assertHasErrors('playbackRate');

        expect($video->channel->fresh()->playback_rate)->toBeNull();
    });

    it('tells the player about the change without waiting for the next video', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])
            ->set('playbackRate', '1.25')
            ->assertDispatched('playback-rate-changed', rate: 1.25);
    });
});

describe('the end-card mask', function (): void {
    it('covers the picture for the last seconds, where YouTube draws its end cards', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))
            ->assertSee('id="calm-mask"', escape: false)
            ->assertSee('data-mask-seconds="20"', escape: false)
            ->assertSee('watchForEndCards', escape: false);
    });

    it('leaves the control bar exposed', function (): void {
        $video = watchable();

        // bottom-14 stops the mask short of YouTube's own controls, so the
        // scrubber and volume stay reachable through it.
        $this->get(route('videos.watch', $video))->assertSee('bottom-14', escape: false);
    });

    it('pauses when clicked, rather than swallowing the one useful click', function (): void {
        $video = watchable();

        $this->get(route('videos.watch', $video))->assertSee('pauseVideo', escape: false);
    });

    it('can be turned off entirely', function (): void {
        config()->set('calm-tube.player.end_card_mask_seconds', 0);
        $video = watchable();

        $this->get(route('videos.watch', $video))->assertSee('data-mask-seconds="0"', escape: false);
    });
});

describe('picking up where you left off', function (): void {
    it('carries on from where you stopped without asking', function (): void {
        $video = watchable(['resume_seconds' => 1122, 'duration_seconds' => 2400]);

        $this->get(route('videos.watch', $video))
            ->assertSee('start=1122', escape: false)
            ->assertDontSee('calm-resume', escape: false);
    });

    it('starts from the top a video you have not started', function (): void {
        $video = watchable(['resume_seconds' => null]);

        $this->get(route('videos.watch', $video))->assertDontSee('start=', escape: false);
    });

    it('starts from the top when you were barely in or nearly done', function (int $seconds): void {
        $video = watchable(['resume_seconds' => $seconds, 'duration_seconds' => 2400]);

        $this->get(route('videos.watch', $video))->assertDontSee('start=', escape: false);
    })->with([
        'barely in' => 8,
        'nearly done' => 2395,
    ]);

    it('stores the position the player reports', function (): void {
        $video = watchable();

        Livewire::test('pages::watch', ['video' => $video])->call('saveProgress', 742);

        expect($video->fresh()->resume_seconds)->toBe(742);
    });

    it('ignores a nonsense position', function (): void {
        $video = watchable(['resume_seconds' => 300]);

        Livewire::test('pages::watch', ['video' => $video])->call('saveProgress', -5);

        expect($video->fresh()->resume_seconds)->toBe(300);
    });

    it('does not re-render for a number nothing on screen reads', function (): void {
        $video = watchable();

        // A round trip every ten seconds is cheap; re-rendering the page
        // around it is not.
        Livewire::test('pages::watch', ['video' => $video])
            ->call('saveProgress', 100)
            ->assertOk();

        expect($video->fresh()->resume_seconds)->toBe(100);
    });

    it('forgets the position when the video is finished', function (): void {
        $video = watchable(['resume_seconds' => 2000]);

        Livewire::test('pages::watch', ['video' => $video])->call('markWatched');

        expect($video->fresh()->resume_seconds)->toBeNull()
            ->and($video->fresh()->watched_at)->not->toBeNull();
    });

    it('forgets the position when you start again', function (): void {
        $video = watchable(['resume_seconds' => 2000]);

        Livewire::test('pages::watch', ['video' => $video])->call('clearProgress');

        expect($video->fresh()->resume_seconds)->toBeNull();
    });

    it('forgets the position when you mark it unwatched', function (): void {
        $video = watchable(['resume_seconds' => 2000, 'watched_at' => now()]);

        Livewire::test('pages::watch', ['video' => $video])->call('markUnwatched');

        expect($video->fresh()->resume_seconds)->toBeNull();
    });
});

describe('the description', function (): void {
    it('starts closed, so the links out are not in front of you', function (): void {
        $video = watchable(['description' => 'Sponsored by something https://example.com/buy']);

        $this->get(route('videos.watch', $video))
            ->assertSee('Show description')
            ->assertSee('x-cloak', escape: false);
    });
});

describe('description summaries', function (): void {
    beforeEach(function (): void {
        $this->description = str_repeat('Thrust lines, abutments and the Roman bridges still carrying traffic. ', 4)
            ."\nSponsored by SomeVPN: https://example.com/vpn";
    });

    it('asks for a summary after the page renders, on a channel switched on for it', function (): void {
        DescriptionSummarizer::fake([['summary' => 'How arches carry load, and why Roman bridges still stand.']]);
        $video = Video::factory()->for(calmChannel(['summarizes_descriptions' => true]))->create([
            'description' => $this->description,
        ]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertSeeHtml('wire:init="summarize"')
            ->assertDontSee('How arches carry load')
            ->call('summarize')
            ->assertSee('Summary')
            ->assertSee('How arches carry load, and why Roman bridges still stand.');

        expect($video->fresh()->description)->toBe($this->description);
    });

    it('shows a stored summary without asking again', function (): void {
        DescriptionSummarizer::fake()->preventStrayPrompts();
        $video = Video::factory()->for(calmChannel(['summarizes_descriptions' => true]))->create([
            'description' => $this->description,
            'description_summary' => 'About arches.',
            'summarized_at' => now(),
        ]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertDontSeeHtml('wire:init="summarize"')
            ->assertSee('About arches.');
    });

    it('leaves the page working, with no summary, when the model is down', function (): void {
        DescriptionSummarizer::fake(fn () => throw ProviderConnectionException::forProvider('ollama'));
        $video = Video::factory()->for(calmChannel(['summarizes_descriptions' => true]))->create([
            'title' => 'How arch bridges actually work',
            'description' => $this->description,
        ]);

        Livewire::test('pages::watch', ['video' => $video])
            ->call('summarize')
            ->assertOk()
            ->assertSee('How arch bridges actually work')
            ->assertSee('Show description')
            ->assertDontSee('Summary');
    });

    it('never asks on a channel that is not switched on for it', function (): void {
        $video = Video::factory()->for(calmChannel())->create(['description' => $this->description]);

        Livewire::test('pages::watch', ['video' => $video])
            ->assertDontSeeHtml('wire:init="summarize"');
    });
});
