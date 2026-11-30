<?php

use App\Jobs\RefreshChannel;
use App\Models\Channel;
use App\Models\ChannelGroup;
use App\Models\Video;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
});

it('shows videos newest first', function (): void {
    $channel = calmChannel();
    Video::factory()->for($channel)->create(['title' => 'Older', 'published_at' => '2026-03-01 12:00:00']);
    Video::factory()->for($channel)->create(['title' => 'Newer', 'published_at' => '2026-03-14 12:00:00']);

    Livewire::test('pages::feed')->assertSeeInOrder(['Newer', 'Older']);
});

it('shows the channel name and archived title on each card', function (): void {
    $video = Video::factory()->for(calmChannel(['custom_name' => 'Bridges Guy']))->create([
        'title' => 'How Arch Bridges Actually Work',
    ]);

    Livewire::test('pages::feed')
        ->assertSee($video->title)
        ->assertSee('Bridges Guy');
});

it('does not show a Short', function (): void {
    $short = Video::factory()->for(calmChannel())->short()->create(['title' => 'A Short You Do Not Want']);

    Livewire::test('pages::feed')->assertDontSee($short->title);
});

it('does not offer a way to show Shorts', function (): void {
    Video::factory()->for(calmChannel())->short()->create();

    Livewire::test('pages::feed')->assertDontSee('Shorts', escape: false);
});

describe('pagination', function (): void {
    it('shows one page of videos at a time', function (): void {
        config()->set('calm-tube.feed.per_page', 24);
        Video::factory()->for(calmChannel())->count(30)->create();

        Livewire::test('pages::feed')->assertViewHas('videos', fn ($videos): bool => $videos->count() === 24);
    });

    it('shows the rest on the next page', function (): void {
        config()->set('calm-tube.feed.per_page', 24);
        Video::factory()->for(calmChannel())->count(30)->create();

        Livewire::test('pages::feed')
            ->call('nextPage')
            ->assertViewHas('videos', fn ($videos): bool => $videos->count() === 6);
    });

    it('hides the pager when everything fits on one page', function (): void {
        Video::factory()->for(calmChannel())->count(3)->create();

        Livewire::test('pages::feed')->assertDontSee('nextPage', escape: false);
    });

    it('offers the pager when there is more than one page', function (): void {
        Video::factory()->for(calmChannel())->count(30)->create();

        Livewire::test('pages::feed')->assertSee('nextPage', escape: false);
    });

    it('uses the configured page size', function (): void {
        config()->set('calm-tube.feed.per_page', 5);
        Video::factory()->for(calmChannel())->count(8)->create();

        Livewire::test('pages::feed')->assertViewHas('videos', fn ($videos): bool => $videos->count() === 5);
    });
});

describe('filters', function (): void {
    /*
     * These assert the paginated set rather than the rendered cards. A card is
     * a nested Livewire component, and on an update request Livewire renders
     * children as empty shells because the browser keeps the existing DOM, so
     * asserting on card markup after set() would test Livewire's diffing
     * rather than the filter.
     */

    it('shows only unwatched videos when asked', function (): void {
        $channel = calmChannel();
        $unwatched = Video::factory()->for($channel)->create(['title' => 'Not Seen Yet']);
        Video::factory()->for($channel)->watched()->create(['title' => 'Already Seen']);

        Livewire::test('pages::feed')
            ->set('filter', 'unwatched')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$unwatched->id]);
    });

    it('shows only the selected channel', function (): void {
        $wanted = Video::factory()->for(calmChannel())->create(['title' => 'From The Channel I Picked']);
        Video::factory()->for(Channel::factory())->create(['title' => 'From Another Channel']);

        Livewire::test('pages::feed')
            ->set('channel', $wanted->channel->youtube_channel_id)
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$wanted->id]);
    });

    it('keeps the filters in the url so they survive a reload', function (): void {
        Livewire::withQueryParams(['filter' => 'unwatched'])
            ->test('pages::feed')
            ->assertSet('filter', 'unwatched');
    });

    it('returns to the first page when a filter changes', function (): void {
        Video::factory()->for(calmChannel())->count(30)->create();

        Livewire::test('pages::feed')
            ->call('nextPage')
            ->set('filter', 'unwatched')
            ->assertSet('paginators.page', 1);
    });
});

describe('saved for later', function (): void {
    it('keeps saved videos off the unwatched tab', function (): void {
        $channel = calmChannel();
        $kept = Video::factory()->for($channel)->create();
        Video::factory()->for($channel)->savedForLater()->create();

        Livewire::test('pages::feed')
            ->set('filter', 'unwatched')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$kept->id]);
    });

    it('shows unwatched and saved videos together on the all tab, but not watched ones', function (): void {
        $channel = calmChannel();
        $unwatched = Video::factory()->for($channel)->create(['published_at' => '2026-03-03 12:00:00']);
        $saved = Video::factory()->for($channel)->savedForLater()->create(['published_at' => '2026-03-02 12:00:00']);
        Video::factory()->for($channel)->create(['published_at' => '2026-03-01 12:00:00', 'watched_at' => now()]);

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$unwatched->id, $saved->id]);
    });

    it('says you are caught up on the all tab once everything is watched', function (): void {
        Video::factory()->for(calmChannel())->watched()->create();

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->assertSee('caught up');
    });

    it('points to saved videos when the unwatched tab is caught up', function (): void {
        Video::factory()->for(calmChannel())->savedForLater()->create();

        Livewire::test('pages::feed')
            ->set('filter', 'unwatched')
            ->assertSee('caught up')
            ->assertSee('Show what you saved');
    });

    it('counts saved videos in the time remaining on the all tab', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->create(['duration_seconds' => 3600]);
        Video::factory()->for($channel)->savedForLater()->create(['duration_seconds' => 600]);

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->assertViewHas('remaining', '1:10');
    });

    it('shows only saved videos on the saved tab', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->create();
        $saved = Video::factory()->for($channel)->savedForLater()->create();

        Livewire::test('pages::feed')
            ->set('filter', 'saved')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$saved->id]);
    });

    it('counts only the saved videos in the time remaining on the saved tab', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->create(['duration_seconds' => 3600]);
        Video::factory()->for($channel)->savedForLater()->create(['duration_seconds' => 600]);

        Livewire::test('pages::feed')
            ->set('filter', 'saved')
            ->assertViewHas('remaining', '0:10');
    });

    it('says so when nothing is saved', function (): void {
        Video::factory()->for(calmChannel())->create();

        Livewire::test('pages::feed')
            ->set('filter', 'saved')
            ->assertSee('Nothing saved for later');
    });
});

describe('sorting', function (): void {
    it('can show the oldest first', function (): void {
        $channel = calmChannel();
        $older = Video::factory()->for($channel)->create(['published_at' => '2026-03-01 12:00:00']);
        $newer = Video::factory()->for($channel)->create(['published_at' => '2026-03-14 12:00:00']);

        Livewire::test('pages::feed')
            ->set('sort', 'oldest')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$older->id, $newer->id]);
    });

    it('orders by the time left to watch, not the length', function (string $sort, array $expected): void {
        $normal = calmChannel();
        $fast = Channel::factory()->create(['playback_rate' => 2.0]);

        // 30 minutes long, 15 at double speed.
        $doubled = Video::factory()->for($fast)->create(['duration_seconds' => 1800]);
        // 20 minutes long, half watched: 10 left.
        $partWatched = Video::factory()->for($normal)->create(['duration_seconds' => 1200, 'resume_seconds' => 600]);
        // 12 minutes long and not started.
        $whole = Video::factory()->for($normal)->create(['duration_seconds' => 720]);
        $unknown = Video::factory()->for($normal)->create(['duration_seconds' => null]);

        $order = ['doubled' => $doubled->id, 'partWatched' => $partWatched->id, 'whole' => $whole->id, 'unknown' => $unknown->id];

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->set('sort', $sort)
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === array_map(fn (string $name): int => $order[$name], $expected));
    })->with([
        'longest first' => ['longest', ['doubled', 'whole', 'partWatched', 'unknown']],
        'shortest first' => ['shortest', ['partWatched', 'whole', 'doubled', 'unknown']],
    ]);

    it('pages through a sort by length', function (): void {
        config()->set('calm-tube.feed.per_page', 2);
        $channel = calmChannel();

        foreach ([300, 900, 600] as $seconds) {
            Video::factory()->for($channel)->create(['duration_seconds' => $seconds]);
        }

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->set('sort', 'longest')
            ->call('nextPage')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('duration_seconds')->all() === [300]
                && $videos->total() === 3);
    });

    it('remembers the sort when you come back', function (): void {
        Livewire::test('pages::feed')->set('sort', 'shortest');

        Livewire::test('pages::feed')->assertSet('sort', 'shortest');
    });
});

describe('empty states', function (): void {
    it('invites you to add a channel when you follow none', function (): void {
        Livewire::test('pages::feed')
            ->assertSee('Add a channel')
            ->assertSee('Nothing here yet');
    });

    it('offers a refresh when channels have no videos yet', function (): void {
        calmChannel();

        Livewire::test('pages::feed')->assertSee('No videos yet');
    });

    it('says you are caught up when nothing is unwatched', function (): void {
        Video::factory()->for(calmChannel())->watched()->create();

        Livewire::test('pages::feed')
            ->set('filter', 'unwatched')
            ->assertSee('caught up');
    });
});

describe('refreshing', function (): void {
    it('refreshes every enabled channel', function (): void {
        Bus::fake([RefreshChannel::class]);
        calmChannel();
        Channel::factory()->create();
        Channel::factory()->disabled()->create();

        Livewire::test('pages::feed')->call('refreshAll');

        Bus::assertDispatchedSyncTimes(RefreshChannel::class, 2);
    });

    it('reports how many new videos arrived', function (): void {
        Storage::fake('images');
        fakeSuccessfulRefresh('feed-single-entry.xml', 'videos.list-single.json');
        calmChannel();

        Livewire::test('pages::feed')
            ->call('refreshAll')
            ->assertSee('1 new video');
    });

    it('says so when nothing new arrived', function (): void {
        Storage::fake('images');
        fakeFeed('feed-empty.xml');
        calmChannel();

        Livewire::test('pages::feed')
            ->call('refreshAll')
            ->assertSee('No new videos');
    });

    it('closes the report once it has been read', function (): void {
        Storage::fake('images');
        fakeFeed('feed-empty.xml');
        calmChannel();

        Livewire::test('pages::feed')
            ->call('refreshAll')
            ->assertSee('No new videos')
            ->call('dismissStatus')
            ->assertSet('status', null)
            ->assertDontSee('No new videos');
    });

    it('reports a channel that failed without hiding the ones that worked', function (): void {
        Storage::fake('images');
        // No key, so the unreachable feed has no uploads playlist to fall back to.
        config()->set('calm-tube.api_key');
        fakeFeedFailure();
        calmChannel();

        Livewire::test('pages::feed')
            ->call('refreshAll')
            ->assertSee('failed');
    });

    it('shows when the feed was last refreshed', function (): void {
        $this->travelTo('2026-03-15 12:00:00');
        calmChannel(['last_refreshed_at' => now()->subMinutes(14)]);

        Livewire::test('pages::feed')->assertSee('14 minutes ago');
    });
});

describe('degraded mode', function (): void {
    it('warns when no API key is configured', function (): void {
        config()->set('calm-tube.api_key');
        Video::factory()->for(calmChannel())->create();

        Livewire::test('pages::feed')->assertSee('API key');
    });

    it('stays quiet when an API key is configured', function (): void {
        Video::factory()->for(calmChannel())->create();

        Livewire::test('pages::feed')->assertDontSee('API key');
    });
});

it('loads each card without querying per video', function (): void {
    Video::factory()->for(calmChannel())->count(24)->create();

    DB::enableQueryLog();
    Livewire::test('pages::feed');
    $queries = count(DB::getQueryLog());

    // A fixed handful (one of them the channel groups for the filter, one the
    // refresh failures behind the problem line), never one per card.
    expect($queries)->toBeLessThan(12);
});

it('redirects a guest to the login page', function (): void {
    auth()->logout();

    $this->get(route('feed'))->assertRedirect(route('login'));
});

describe('remembering the filter', function (): void {
    it('picks up the filter it was last left on', function (): void {
        session()->put('calm-tube.feed.filter', 'unwatched');

        Livewire::withQueryParams([])
            ->test('pages::feed')
            ->assertSet('filter', 'unwatched');
    });

    it('lets the url win over what was remembered', function (): void {
        session()->put('calm-tube.feed.filter', 'unwatched');

        Livewire::withQueryParams(['filter' => 'all'])
            ->test('pages::feed')
            ->assertSet('filter', 'all');
    });

    it('remembers a filter as soon as it changes', function (): void {
        Livewire::test('pages::feed')->set('filter', 'unwatched');

        expect(session('calm-tube.feed.filter'))->toBe('unwatched');
    });

    it('remembers the channel filter too', function (): void {
        $channel = calmChannel();

        Livewire::test('pages::feed')->set('channel', $channel->youtube_channel_id);

        expect(session('calm-tube.feed.channel'))->toBe($channel->youtube_channel_id);
    });
});

describe('clearing a page', function (): void {
    it('marks everything on the page as watched in one action', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->count(5)->create();

        Livewire::test('pages::feed')->call('markPageWatched');

        expect(Video::query()->whereNull('watched_at')->count())->toBe(0);
    });

    it('only touches the page in front of you', function (): void {
        $channel = calmChannel();
        config()->set('calm-tube.feed.per_page', 3);
        Video::factory()->for($channel)->count(8)->create();

        Livewire::test('pages::feed')->call('markPageWatched');

        expect(Video::query()->whereNull('watched_at')->count())->toBe(5);
    });

    it('can be taken back', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->count(4)->create();

        Livewire::test('pages::feed')
            ->call('markPageWatched')
            ->call('undoBulk');

        expect(Video::query()->whereNull('watched_at')->count())->toBe(4);
    });

    it('offers no undo once its message is closed', function (): void {
        Video::factory()->for(calmChannel())->count(2)->create();

        Livewire::test('pages::feed')
            ->call('markPageWatched')
            ->call('dismissStatus')
            ->assertSet('undoable', [])
            ->assertDontSee('Undo');
    });

    it('puts back only what it marked, never what you had already watched', function (): void {
        $channel = calmChannel();
        $already = Video::factory()->for($channel)->watched()->create();
        Video::factory()->for($channel)->count(2)->create();

        Livewire::test('pages::feed')
            ->call('markPageWatched')
            ->call('undoBulk');

        expect($already->fresh()->watched_at)->not->toBeNull()
            ->and(Video::query()->whereNull('watched_at')->count())->toBe(2);
    });

    it('clears any position stored in the videos it marks', function (): void {
        $video = Video::factory()->for(calmChannel())->partlyWatched()->create();

        Livewire::test('pages::feed')->call('markPageWatched');

        expect($video->fresh()->resume_seconds)->toBeNull();
    });

    it('says so when there was nothing to clear', function (): void {
        Video::factory()->for(calmChannel())->watched()->count(2)->create();

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->call('markPageWatched')
            ->assertSee('already watched');
    });

    it('reports how many it marked', function (): void {
        Video::factory()->for(calmChannel())->count(3)->create();

        Livewire::test('pages::feed')->call('markPageWatched')->assertSee('3 videos marked as watched');
    });
});

describe('the default filter', function (): void {
    it('opens on what you have not seen', function (): void {
        Livewire::test('pages::feed')->assertSet('filter', 'unwatched');
    });

    it('takes the default from configuration', function (): void {
        config()->set('calm-tube.feed.default_filter', 'all');

        Livewire::test('pages::feed')->assertSet('filter', 'all');
    });

    it('still prefers whatever you last chose', function (): void {
        session()->put('calm-tube.feed.filter', 'all');

        Livewire::test('pages::feed')->assertSet('filter', 'all');
    });

    it('asks you to refresh rather than congratulating you on an empty library', function (): void {
        calmChannel();

        // "All caught up" is only true if there was anything to catch up on.
        Livewire::test('pages::feed')
            ->assertSee('No videos yet')
            ->assertDontSee('all caught up');
    });
});

describe('sampled channels in the feed', function (): void {
    it('leaves set-aside videos out of the feed', function (): void {
        $channel = calmChannel(['sample_limit' => 1]);
        $kept = Video::factory()->for($channel)->create(['title' => 'The Long One']);
        Video::factory()->for($channel)->setAside()->create(['title' => 'An Offcut']);

        Livewire::test('pages::feed')
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$kept->id]);
    });

    it('says what the rule did rather than quietly dropping things', function (): void {
        $this->travelTo(now()->next('Thursday')->setTime(12, 0));
        $channel = calmChannel(['sample_limit' => 3]);
        Video::factory()->for($channel)->create();
        Video::factory()->for($channel)->setAside()->count(11)->create(['published_at' => now()->subDay()]);

        Livewire::test('pages::feed')
            ->assertSee('Sampling set aside 11 videos.')
            ->assertSee('Published this week (since Monday)')
            ->assertSee('See your channels.');
    });

    it('counts only this week, not everything ever set aside', function (): void {
        $this->travelTo(now()->next('Wednesday')->setTime(12, 0));
        $channel = calmChannel(['sample_limit' => 3]);
        Video::factory()->for($channel)->setAside()->count(2)->create(['published_at' => now()->startOfWeek()->addHour()]);
        Video::factory()->for($channel)->setAside()->count(5)->create(['published_at' => now()->startOfWeek()->subHour()]);

        Livewire::test('pages::feed')->assertSee('Sampling set aside 2 videos.');
    });

    it('stays quiet when everything set aside is from an earlier week', function (): void {
        $channel = calmChannel(['sample_limit' => 3]);
        Video::factory()->for($channel)->setAside()->count(4)->create(['published_at' => now()->subWeeks(2)]);

        Livewire::test('pages::feed')->assertDontSee('Sampling set aside');
    });

    it('leaves the channel names out to keep it short', function (): void {
        $channel = calmChannel(['sample_limit' => 3]);
        Video::factory()->for($channel)->setAside()->create(['published_at' => now()]);

        Livewire::test('pages::feed')
            ->assertSee('Sampling set aside 1 video.')
            ->assertDontSee('videos from');
    });

    it('stays quiet when no channel is sampled', function (): void {
        Video::factory()->for(calmChannel())->count(2)->create();

        Livewire::test('pages::feed')->assertDontSee('Sampling set aside');
    });

    it('stays quiet when a sampled channel has had nothing set aside', function (): void {
        $channel = calmChannel(['sample_limit' => 10]);
        Video::factory()->for($channel)->count(2)->create();

        Livewire::test('pages::feed')->assertDontSee('Sampling set aside');
    });
});

describe('refreshing a feed nobody has looked at', function (): void {
    it('asks the page to refresh itself when the library has gone stale', function (): void {
        calmChannel(['last_refreshed_at' => now()->subHours(9)]);

        // wire:init, so the grid is on screen before any of it starts.
        Livewire::test('pages::feed')->assertSee('wire:init="autoRefresh"', escape: false);
    });

    it('does not when it was refreshed recently', function (): void {
        calmChannel(['last_refreshed_at' => now()->subMinutes(20)]);

        Livewire::test('pages::feed')->assertDontSee('wire:init="autoRefresh"', escape: false);
    });

    it('treats a channel that has never been refreshed as stale', function (): void {
        Channel::factory()->neverRefreshed()->create();

        Livewire::test('pages::feed')->assertSee('wire:init="autoRefresh"', escape: false);
    });

    it('stays quiet when following nothing', function (): void {
        Livewire::test('pages::feed')->assertDontSee('wire:init="autoRefresh"', escape: false);
    });

    it('can be turned off', function (): void {
        config()->set('calm-tube.refresh.auto_after_hours', 0);
        calmChannel(['last_refreshed_at' => now()->subDays(5)]);

        Livewire::test('pages::feed')->assertDontSee('wire:init="autoRefresh"', escape: false);
    });

    it('refreshes every enabled channel when it runs', function (): void {
        Bus::fake([RefreshChannel::class]);
        calmChannel(['last_refreshed_at' => now()->subHours(9)]);
        Channel::factory()->create(['last_refreshed_at' => now()->subHours(9)]);
        Channel::factory()->disabled()->create(['last_refreshed_at' => now()->subHours(9)]);

        Livewire::test('pages::feed')->call('autoRefresh');

        Bus::assertDispatchedSyncTimes(RefreshChannel::class, 2);
    });

    it('goes a few channels per request so none outlasts the proxy', function (): void {
        Bus::fake([RefreshChannel::class]);
        config()->set('calm-tube.refresh.auto_batch_seconds', 0);
        calmChannel(['last_refreshed_at' => now()->subHours(9)]);
        Channel::factory()->count(2)->create(['last_refreshed_at' => now()->subHours(9)]);

        $component = Livewire::test('pages::feed')->call('autoRefresh');

        Bus::assertDispatchedSyncTimes(RefreshChannel::class, 1);
        $component->assertJs('$wire.autoRefresh()');

        $component->call('autoRefresh')->call('autoRefresh');

        Bus::assertDispatchedSyncTimes(RefreshChannel::class, 3);
        $component->assertNoJs()->assertSet('refreshQueue', []);
    });

    it('starts with the channel that has waited longest', function (): void {
        Bus::fake([RefreshChannel::class]);
        config()->set('calm-tube.refresh.auto_batch_seconds', 0);
        calmChannel(['last_refreshed_at' => now()->subHours(3)]);
        $longest = Channel::factory()->create(['last_refreshed_at' => now()->subDays(2)]);

        Livewire::test('pages::feed')->call('autoRefresh');

        Bus::assertDispatchedSync(RefreshChannel::class, fn (RefreshChannel $job): bool => $job->channel->is($longest));
    });

    it('does nothing at all when the feed is fresh', function (): void {
        Bus::fake([RefreshChannel::class]);
        calmChannel(['last_refreshed_at' => now()->subMinutes(5)]);

        Livewire::test('pages::feed')->call('autoRefresh');

        Bus::assertNotDispatchedSync(RefreshChannel::class);
    });
});

describe('videos that arrive while you are reading', function (): void {
    it('announces them rather than sliding them into the grid', function (): void {
        $channel = calmChannel(['last_refreshed_at' => now()->subHours(9)]);
        $alreadyHere = Video::factory()->for($channel)->create();

        $component = Livewire::test('pages::feed');

        // Stand in for what a refresh would have created.
        $this->travelTo(now()->addMinute());
        $arrived = Video::factory()->for($channel)->create();

        $component->set('heldBackSince', now()->subSeconds(30)->toDateTimeString())
            ->set('heldBackCount', 1)
            ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$alreadyHere->id])
            ->assertSee('arrived while you were away')
            ->assertSee('Show them');

        expect($arrived->exists)->toBeTrue();
    });

    it('shows them the moment you ask', function (): void {
        $channel = calmChannel();
        $alreadyHere = Video::factory()->for($channel)->create();
        $this->travelTo(now()->addMinute());
        $arrived = Video::factory()->for($channel)->create();

        Livewire::test('pages::feed')
            ->set('heldBackSince', now()->subSeconds(30)->toDateTimeString())
            ->set('heldBackCount', 1)
            ->call('showNew')
            ->assertViewHas('videos', fn ($videos): bool => $videos->contains($arrived))
            ->assertSet('heldBackSince', null);

        expect($alreadyHere->exists)->toBeTrue();
    });

    it('holds nothing back when you pressed refresh yourself', function (): void {
        Bus::fake([RefreshChannel::class]);
        calmChannel();

        // You asked, so you want to see the result, not a button about it.
        Livewire::test('pages::feed')
            ->set('heldBackSince', now()->toDateTimeString())
            ->call('refreshAll')
            ->assertSet('heldBackSince', null)
            ->assertSet('heldBackCount', 0);
    });

    it('says nothing when a refresh found nothing', function (): void {
        Storage::fake('images');
        fakeFeed('feed-empty.xml');
        calmChannel(['last_refreshed_at' => now()->subHours(9)]);

        Livewire::test('pages::feed')
            ->call('autoRefresh')
            ->assertSet('heldBackCount', 0)
            ->assertDontSee('arrived while you were away');
    });
});

it('keeps reading list videos from unfollowed channels out of the feed', function (): void {
    calmChannel();
    Video::factory()
        ->for(Channel::factory()->unfollowed()->create())
        ->create(['title' => 'From the reading list']);

    Livewire::test('pages::feed', ['filter' => 'all'])
        ->assertDontSee('From the reading list');
});

it('asks you to follow a channel when the only ones archived are unfollowed', function (): void {
    Channel::factory()->unfollowed()->create();

    Livewire::test('pages::feed')->assertSee('Follow a channel to start building your feed.');
});

it('keeps reading list videos from followed channels out of the feed', function (): void {
    Video::factory()->for(calmChannel())->onReadingList()->create(['title' => 'From the reading list']);

    Livewire::test('pages::feed', ['filter' => 'all'])
        ->assertDontSee('From the reading list');
});

describe('remaining watch time', function (): void {
    it('adds up what is left to watch in the heading', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->create(['duration_seconds' => 3600]);
        Video::factory()->for($channel)->create(['duration_seconds' => 1500]);

        Livewire::test('pages::feed')
            ->assertViewHas('remaining', '1:25')
            ->assertSeeHtml('· 1:25 left</span>');
    });

    it('counts each video as its card does', function (): void {
        $fast = calmChannel(['playback_rate' => 2.0, 'outro_seconds' => 60]);
        Video::factory()->for($fast)->create(['duration_seconds' => 1260]);
        Video::factory()->for(Channel::factory())->create(['duration_seconds' => 1200, 'resume_seconds' => 600]);

        // 10 minutes at double speed without the outro, and the 10 left of the other.
        Livewire::test('pages::feed')->assertViewHas('remaining', '0:20');
    });

    it('counts nothing for a watched video on the all tab', function (): void {
        $channel = calmChannel();
        Video::factory()->for($channel)->create(['duration_seconds' => 600]);
        Video::factory()->for($channel)->watched()->create(['duration_seconds' => 6000]);

        Livewire::test('pages::feed')
            ->set('filter', 'all')
            ->assertViewHas('remaining', '0:10');
    });

    it('counts every page, not only the one in front of you', function (): void {
        config()->set('calm-tube.feed.per_page', 2);
        Video::factory()->for(calmChannel())->count(3)->create(['duration_seconds' => 600]);

        Livewire::test('pages::feed')->assertViewHas('remaining', '0:30');
    });

    it('follows the channel filter', function (): void {
        $wanted = Video::factory()->for(calmChannel())->create(['duration_seconds' => 600]);
        Video::factory()->for(Channel::factory())->create(['duration_seconds' => 6000]);

        Livewire::test('pages::feed')
            ->set('channel', $wanted->channel->youtube_channel_id)
            ->assertViewHas('remaining', '0:10');
    });

    it('leaves the heading alone when there is nothing left', function (): void {
        Video::factory()->for(calmChannel())->watched()->create(['duration_seconds' => 600]);

        Livewire::test('pages::feed')
            ->assertViewHas('remaining', fn (?string $remaining): bool => $remaining === null)
            ->assertDontSee('remaining');
    });
});

describe('the group filter', function (): void {
    beforeEach(function (): void {
        $this->learning = ChannelGroup::factory()->create(['name' => 'Learning']);
        $teacher = Channel::factory()->create(['channel_group_id' => $this->learning->id]);
        $loose = Channel::factory()->create();

        Video::factory()->for($teacher)->create(['title' => 'A lesson', 'duration_seconds' => 600]);
        Video::factory()->for($loose)->create(['title' => 'Ungrouped thing', 'duration_seconds' => 1200]);
    });

    it('narrows the feed and the time left to one group', function (): void {
        Livewire::withQueryParams(['group' => (string) $this->learning->id, 'filter' => 'all'])
            ->test('pages::feed')
            ->assertSee('A lesson')
            ->assertDontSee('Ungrouped thing')
            ->assertViewHas('remaining', '0:10');
    });

    it('still shows channels with no group under all channels', function (): void {
        Livewire::withQueryParams(['filter' => 'all'])
            ->test('pages::feed')
            ->assertSee('A lesson')
            ->assertSee('Ungrouped thing')
            ->assertViewHas('remaining', '0:30');
    });

    it('is remembered like the other filters', function (): void {
        Livewire::test('pages::feed')->set('group', (string) $this->learning->id);

        expect(session('calm-tube.feed.group'))->toBe((string) $this->learning->id);

        Livewire::withQueryParams([])->test('pages::feed')->assertSet('group', (string) $this->learning->id);
    });

    it('forgets a remembered group that no longer exists', function (): void {
        session()->put('calm-tube.feed.group', '999');

        Livewire::withQueryParams([])->test('pages::feed')->assertSet('group', '');
    });

    it('offers the filter only once a group exists', function (): void {
        Livewire::test('pages::feed')->assertSee('All groups');

        ChannelGroup::query()->update(['name' => 'Gone']);
        Channel::query()->update(['channel_group_id' => null]);
        ChannelGroup::query()->delete();

        Livewire::test('pages::feed')->assertDontSee('All groups');
    });
});
