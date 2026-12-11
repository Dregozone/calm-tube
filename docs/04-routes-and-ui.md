# 04 — Routes and UI

## Route table

All app routes sit behind `auth`. Livewire 4 page components are registered with
`Route::livewire()`; only the three image endpoints are plain controllers.

| Method | URI | Component / action | Name |
| --- | --- | --- | --- |
| GET | `/` | redirect to `feed` | `home` |
| GET | `/feed` | `pages::feed` | `feed` |
| GET | `/watch/{video}` | `pages::watch` | `videos.watch` |
| GET | `/channels` | `pages::channels.index` | `channels.index` |
| GET | `/channels/{channel}` | `pages::channels.show` | `channels.show` |
| GET | `/music` | `pages::music` | `music` |
| GET | `/videos` | `pages::videos` | `videos.index` |
| GET | `/courses` | `pages::courses` | `courses.index` |
| GET | `/history` | `pages::history` | `history` |
| GET | `/settings/health` | `pages::settings.health` | `health.show` |
| GET | `/search` | `pages::search` | `search` |
| GET | `/thumbnails/{video}` | `ThumbnailController` | `thumbnails.show` |
| GET | `/avatars/{channel}` | `AvatarController` | `avatars.show` |
| GET | `/music/{mix}/thumbnail` | `MixThumbnailController` | `mixes.thumbnail` |

```php
// routes/web.php
Route::redirect('/', '/feed')->name('home');

Route::middleware('auth')->group(function (): void {
    Route::livewire('feed', 'pages::feed')->name('feed');
    Route::livewire('watch/{video}', 'pages::watch')->name('videos.watch');
    Route::livewire('channels', 'pages::channels.index')->name('channels.index');
    Route::livewire('channels/{channel}', 'pages::channels.show')->name('channels.show');
    Route::livewire('music', 'pages::music')->name('music');
    Route::livewire('videos', 'pages::videos')->name('videos.index');
    Route::livewire('courses', 'pages::courses')->name('courses.index');
    Route::livewire('history', 'pages::history')->name('history');
    Route::livewire('search', 'pages::search')->name('search');

    Route::get('thumbnails/{video}', ThumbnailController::class)->name('thumbnails.show');
    Route::get('avatars/{channel}', AvatarController::class)->name('avatars.show');
    Route::get('music/{mix}/thumbnail', MixThumbnailController::class)->name('mixes.thumbnail');
});
```

**Route model binding.** `Video` uses `youtube_video_id` as its route key, so watch URLs read
`/watch/dQw4w9WgXcQ` and map 1:1 to YouTube's own IDs. `Channel` uses `youtube_channel_id` for
the same reason.

```php
// Video.php
public function getRouteKeyName(): string
{
    return 'youtube_video_id';
}
```

### Everything else is a Livewire method, not a route

Adding, editing, disabling and deleting channels, marking watched, hiding videos and
refreshing are all component methods invoked with `wire:click`. There are no POST/PATCH/DELETE
routes, no form controllers and no CSRF plumbing to write.

| Action | Lives on | Method |
| --- | --- | --- |
| Add a channel | `pages::channels.index` | `addChannel()` |
| Rename / toggle / delete | `pages::channels.index`, `pages::channels.show` | `save()`, `toggleEnabled()`, `delete()` |
| Refresh all | `pages::feed` | `refreshAll()` |
| Refresh one channel | `channels.index`, `channels.show` | `refreshChannel($id)` |
| Mark watched / unwatched | `video-card`, `pages::watch` | `toggleWatched()` |
| Hide / unhide | `video-card` | `hide()`, `unhide()` |

### Authentication

Fortify stays as the starter kit configured it. After creating the single account,
registration is closed in `FortifyServiceProvider`:

```php
Fortify::ignoreRoutes();            // or, more surgically:
// config/fortify.php -> 'features' => [] minus Features::registration()
```

The `verified` middleware is **not** used — local mail would make email verification an
obstacle with no benefit. `auth` alone is the gate.

Nav: the Flux sidebar from the starter kit keeps exactly two items, **Feed** and **Channels**.
The dashboard placeholder page and its nav entry are removed in Phase 1.

---

## Screen 1 — Feed (`/feed`)

The home of the app. One reverse-chronological grid across all enabled channels.

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ CALM TUBE          Feed   Channels                              [avatar ▾]   │
├──────────────────────────────────────────────────────────────────────────────┤
│                                                                              │
│  Feed · 3:25 left               Last refreshed 14 min ago  [ ⟳ Refresh all ] │
│                                                                              │
│  [ All | Unwatched | Saved ]          [ ◉ All channels ▾ ] [ ⇅ Newest first ▾ ]│
│                                                                              │
│  ┌────────────────────┐  ┌────────────────────┐  ┌────────────────────┐      │
│  │                    │  │                    │  │░░░░░░░░░░░░░░░░░░░░│      │
│  │     thumbnail      │  │     thumbnail      │  │░░░  watched     ░░░│      │
│  │             ┌─────┐│  │             ┌─────┐│  │░░░░░░░░░░░ ┌─────┐░│      │
│  │             │12:04││  │             │ 7:31││  │░░░░░░░░░░░ │21:56│░│      │
│  └─────────────┴─────┘┘  └─────────────┴─────┘┘  └────────────┴─────┴─┘      │
│   How arch bridges       The quiet part of       Why this keeps happening    │
│   actually work          soldering                                           │
│   ◉ Practical Eng.       ◉ Applied Science       ◉ Technology Connections    │
│   3 days ago             5 days ago              1 week ago  ·  watched      │
│   [ ✓ watched ]  [ ✕ ]   [ ✓ watched ]  [ ✕ ]    [ ↺ unwatch ]  [ ✕ ]        │
│                                                                              │
│  ┌────────────────────┐  ┌────────────────────┐  ┌────────────────────┐      │
│  │        ...         │  │        ...         │  │        ...         │      │
│                                                                              │
│                   Showing 1–18 of 312                                        │
│                        [ ← Previous ]   [ Next → ]                           │
└──────────────────────────────────────────────────────────────────────────────┘
```

**Grid:** 1 column on mobile, 2 on `md`, 3 on `xl`. 18 per page (`calm-tube.feed.per_page`). Cards are 16:9.

**Card anatomy** — thumbnail (archived, `/thumbnails/{id}`), duration badge bottom-right,
archived title (2 lines, then truncate), channel avatar + display name, relative date.
Watched cards are dimmed to ~55% opacity with a "watched" marker; hover reveals the actions.

Two facts about a video can sit across the top left of its thumbnail, clear of the hover
actions top right: **Can't play here** (amber, `not_embeddable_at` set — YouTube will only play
it on youtube.com) and **Was live** (`streamed_at` set — it began as a stream, hover for when).
A video you have written a note on carries a small, quiet pencil at the end of its meta line;
no count, nothing else.

**Filters:** `all | unwatched | saved` segmented control, a sort dropdown and a channel
dropdown. On a phone the tabs share one row with a single filter button instead: sort and
channel sit behind it in a bottom sheet, the button counts how many of the two are changed from
the default, and each one changed shows as a chip beneath the tabs that puts it back with a tap.
The refresh button is icon-only there, and "Last refreshed" is left off. Once any channel
group exists, a **group** dropdown sits beside the channel dropdown (and a Group choice in the
phone sheet, counted and chipped like the others); with no groups it isn't shown at all.
Channels with no group appear under "All groups" as before. The remaining-time heading follows
the group filter. All four are Livewire `#[Url]` properties, so the state lives in the query string
(`/feed?filter=unwatched&sort=shortest&channel=UC…`) and survives refreshes and the back button;
they are remembered in the session too, so coming back from a video lands on the same view.
Changing any of them resets to page 1.

**Saved for later:** "Save for later" on the watch page sets `saved_for_later_at`, which moves
the video off the Unwatched tab and onto Saved (a channel can also save its new videos as they
arrive: see the channel editor's "Save new videos for later"); All still shows it, as All is everything still
to watch, saved or not. Watched videos are left off every feed tab and are found on their
channel's page instead. It is only somewhere to put a video for
another time: watching it, or hiding it, clears the flag, and marking it unwatched again does not
bring it back.

**Sort:** newest first by default, then oldest first, longest first and shortest first. The
length sorts use the time left to watch, the same figure as the card's badge (channel speed
applied, outro left off, only what is left of one part watched), so they are ranked in PHP across
the whole filtered set and only the page shown is loaded in full. A video of unknown length goes
last either way. These are orders you choose; the app never picks one for you.

**Remaining watch time:** the heading carries how long everything the filters show would take
to watch — `Feed (3:25 remaining)`, shortened to `Feed (3:25)` below `sm`. It is the sum of each
unwatched video's card time (channel speed applied, outro left off, only what is left of one
you are part way through) across every page, not just the one on screen. Watched videos count
nothing; All adds the saved videos to Unwatched's figure; the channel filter narrows it. Nothing to add up,
and the parenthesis is left off rather than claiming `0:00`.

**No Shorts filter exists**, because Shorts are never stored in a displayable state. This is
intentional: see [01-overview.md](01-overview.md#non-goals).

**Pagination:** `WithPagination`, Previous/Next only, `scrollTo: false` so the page doesn't
jump. The count line makes the finiteness visible — that's the calm part.

### Feed states

**Empty — no channels yet**

```
                        ┌──────────────────────────┐
                        │                          │
                        │   Nothing here yet.      │
                        │                          │
                        │   Add a channel to start │
                        │   building your feed.    │
                        │                          │
                        │     [ Add a channel ]    │
                        └──────────────────────────┘
```

**Empty — channels exist, no videos yet**

> No videos yet. Refresh to fetch the latest uploads from your 4 channels.
> `[ ⟳ Refresh all ]`

**Empty — filter matches nothing**

> You're all caught up. What you have watched is kept on each channel's page.
> → `[ Show what you saved ]` (Unwatched tab only, and only when something is saved)

A deliberately terminal, satisfying message. No "discover more" anything.

**Refreshing**

The button becomes a spinner via `wire:loading`, filters and cards disable, and the header
line reads "Refreshing 12 channels…". Implemented with `wire:loading.attr="disabled"` and
`data-loading:opacity-50`.

**Refresh finished** — a Flux toast, auto-dismissing after ~5s:

| Outcome | Message |
| --- | --- |
| New videos | "3 new videos from 2 channels." |
| Nothing new | "No new videos." |
| Partial failure | "2 new videos. 1 channel failed to refresh — see Channels." |
| All failed | "Refresh failed. Check your connection." (error variant) |

**Something is wrong** — one warning callout above the grid, one line per problem, shown
only while it is true (`App\Services\FeedProblems`):

> ⚠ No YouTube API key set, so durations are unavailable. Add YOUTUBE_API_KEY to your .env.
> ⚠ Practical Engineering is not refreshing. See your channels.
> ⚠ Shorts detection may have stopped working: the Short abc was taken for an ordinary video.
> ⚠ Today's YouTube API quota is used up, so new videos have no durations until it resets.
> ⚠ The model did not answer, so last week from Weekly Talks was picked by length.

- **A channel not refreshing:** an enabled channel whose last `health.failed_refreshes` (3)
  refreshes since its last success all failed (`refresh_runs`), or which has not refreshed
  successfully for `health.channel_stale_days` (3) days. Named, with a link to Channels.
- **Shorts canary failing:** see
  [05-youtube-integration.md](05-youtube-integration.md#the-canary).
- **Quota:** YouTube refused a request for quota today (remembered in the cache for the rest of
  YouTube's day), or the day's counted units reached `quota.daily_limit`.
- **Weekly pick:** a weekly channel's last closed week was settled by length because the model
  never answered within `weekly.grace_days`, until the next week is decided.

It never blocks the feed, and there is no badge, count or dot in the navigation or the tab
title: just the lines, where you already are. The ✕ dismisses them for the session until the
set of problems changes. The counts behind it are a fixed handful of queries, whatever the
number of channels.

---

## Screen 2 — Watch (`/watch/{video}`)

One video, its metadata, and nothing that suggests another.

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ CALM TUBE          Feed   Channels                              [avatar ▾]   │
├──────────────────────────────────────────────────────────────────────────────┤
│  ← Back to feed                                                              │
│                                                                              │
│      ┌────────────────────────────────────────────────────────────┐          │
│      │                                                            │          │
│      │                                                            │          │
│      │            youtube-nocookie.com embedded player            │          │
│      │                                                            │          │
│      │                                                            │          │
│      └────────────────────────────────────────────────────────────┘          │
│                                                                              │
│      How arch bridges actually work                                          │
│      ◉ Practical Engineering · 3 days ago · 12:04                            │
│                                                                              │
│      [ ✓ Mark as watched ]        [ Open on YouTube ↗ ]                      │
│                                                                              │
│      ────────────────────────────────────────────────────────────            │
│      The arch is the oldest structural form still in use, and                │
│      the reason is geometry rather than materials...                         │
│                                                                              │
│      Referenced in this video:                                               │
│      https://example.com/paper.pdf                                           │
│      ────────────────────────────────────────────────────────────            │
└──────────────────────────────────────────────────────────────────────────────┘
```

**Player:** 16:9, centred, and as large as the viewport allows. Its width is capped by the
height left over rather than by a fixed pixel figure —
`max-width: min(100%, calc((100dvh - 11rem) * 16 / 9 + 2rem))` — so the whole player is always
on screen and never smaller than it needs to be. Embed parameters and the IFrame API wiring
are specified in [05-youtube-integration.md](05-youtube-integration.md#the-embed).

**Playback speed** is a property of the channel, not of the video: some presenters are worth
watching at 1.5x or 2x every time, and choosing that once beats reaching for the player's menu
on every upload. The select on this page writes `channels.playback_rate`, applies immediately
to what is playing, and applies to every later video from that channel. Allowed rates come
from `calm-tube.player.playback_rates`, and a rate outside that list is refused rather than
handed to a player that would reject it anyway. The `<` and `>` keys step down and up the same
list, stopping at either end, and save exactly as the select does.

**Title** is the archived one — the same string you saw on the card, regardless of what the
video is called on YouTube today.

**Description** starts closed behind a "Show description" toggle. A description is mostly
links out — sponsors, socials, the author's other videos — and none of that should be in front
of you while you are deciding what to watch. Opened, it is rendered with `e()` then a linkifier
that wraps bare URLs in `<a target="_blank" rel="noopener noreferrer">`, newlines preserved with
`whitespace-pre-line`. In the same pass (so a URL is consumed whole first, and numbers inside it
are never read as times), `m:ss`, `mm:ss` and `h:mm:ss` timestamps become buttons carrying
`data-calm-seek`; clicking one calls `player.seekTo(seconds, true)` and plays. A timestamp at or
past the video's duration, when that is known, is left as plain text: it is a time of day or a
score, not a moment in this video. All of it is `App\Support\DescriptionRenderer`.

**Summary:** on a channel switched on for it ("Summarize descriptions" in the channel's
settings, off by default), two plain sentences on what the video covers sit above the closed
description, headed "Summary". They are written once, by the AI model, the first time the video
is opened: the page renders as usual and then asks (`wire:init="summarize"`, as stale refreshes
do), so a slow or absent model never holds it up. `App\Services\DescriptionSummaries` skips a
description under `calm-tube.summaries.min_chars` and never asks about a video twice once the
model has answered (`videos.summarized_at`); if the model is unreachable nothing is stored and
the next visit asks again. The archived description is never changed. The summary only
describes: it never says whether the video is worth watching. `php artisan calm:summarize
--limit=20` works through a backlog, newest first; it is not scheduled.

**Chapters:** when the archived description has a chapter list (YouTube's own rule: three or
more lines starting or ending with a timestamp, in order, the first at `0:00`), it is shown as
a plain list above the description, closed behind "Show chapters" in the same way, each time a
seek button. It is read from the archived description only, so chapters the uploader edits
later are never followed.

**"Open on YouTube"** links to `https://www.youtube.com/watch?v={id}`, `target="_blank"`,
`rel="noopener noreferrer"`. Always present, never hidden — it's the pressure valve that makes
the rest of the app's restrictions tolerable.

**Your notes:** under the actions, a plain list of your notes on the video and a box to add
one (`components/⚡video-notes`, `video_notes`). **At the current time** pins the note being
written to where the player is (the watch page exposes `window.calmCurrentTime()`); a pinned
note starts with its timestamp, a `data-calm-seek` button like the description's. Each note can
be edited (emptying it deletes it) or deleted after a confirm. Ctrl/⌘+Enter adds or saves;
Escape cancels an edit. Several notes per video rather than one field, so each can carry its
own moment.

### The end-of-video panel

When the IFrame API reports `ENDED`, an overlay covers the player area before YouTube's
end-screen grid can be read, and the video is marked watched automatically. A separate modal,
fixed to the viewport, then counts down and returns you to the list you came from.

**Both are `wire:ignore`.** They are shown by toggling classes from JavaScript, and marking the
video watched re-renders the component; without `wire:ignore` Livewire's morph restores the
server-rendered `hidden` and the countdown runs invisibly to its end. That is not hypothetical
— it is what shipped first.

```
      ┌────────────────────────────────────────────────────────────┐
      │                                                            │
      │                        Finished.                           │
      │                                                            │
      │            [ ← Back to feed ]                              │
      │            [ Next unwatched from Practical Engineering ]   │
      │            [ ↺ Replay ]                                    │
      │                                                            │
      └────────────────────────────────────────────────────────────┘
```

- The "next unwatched" button only renders when such a video exists; it is a **link, not an
  autoplay** — you click, or you don't.
- "Replay" calls `player.seekTo(0)` and hides the overlay.
- Marking watched happens via `$wire.markWatched()`, so a page reload shows the new state.

### Starting

The video you clicked plays without a second click: `autoplay=1`, plus a `playVideo()` on
ready in case the browser refused the first attempt. If it refuses both, the poster stays and
the play button is where it always was.

This is not the autoplay the app exists to avoid. That one chooses the *next* video for you,
and nothing here ever will. A part-watched video plays too, from where you stopped.
`calm-tube.player.autoplay` turns it off.

### Resuming

The embedded player forgets where you were between visits, so the position is written to
`videos.resume_seconds` every ten seconds while the video plays, on pause, on `pagehide`, and on
`livewire:navigating`. That last one also stops the timers and destroys the player: a
`wire:navigate` visit fires no `pagehide`, and a timer left running goes on writing the old
page's position over every later visit to the same video.
`saveProgress()` calls `skipRender()`: a round trip every ten seconds is cheap, re-rendering
the page around it is not.

Reopening a part-watched video **carries on** from where you stopped, without asking: the embed
URL gets `start=<resume_seconds>`, so the first frame you see is the right one rather than a
flash of the opening before a seek. Going back to the start is the player's own timeline, or
`←`. Below fifteen seconds in, or within fifteen seconds of the end, there is nothing worth
resuming and the video starts from the top.

Finishing, replaying, starting again, and marking watched or unwatched all clear the position.

On a card it shows as a thin bar across the bottom of the thumbnail and a "stopped at 18:42"
line. No percentage and no label: it is a record of where you got to, not a nudge to go back.

### The end-card mask

YouTube draws clickable end cards over the last seconds of a video, inside the iframe, where
no embed parameter reaches them. For that stretch a transparent layer covers the picture and
swallows the clicks.

It stops short of the control bar, so the scrubber and volume stay reachable, and a click on
it pauses rather than doing nothing — pausing is what clicking a video is for, and the mask
should not take that away. Paused, it lifts: the picture is then yours to look at.

Remaining time is polled once a second rather than scheduled, because it moves with both
seeking and playback speed. `calm-tube.player.end_card_mask_seconds` sets the window, and 0
turns it off. It does not apply in fullscreen, where the iframe is on top of everything.

### The countdown

```
             ┌──────────────────────────────────┐
             │   Returning to your videos in    │
             │                                  │
             │                5                 │
             │                                  │
             │  Stay on this page to keep the   │
             │  countdown from finishing.       │
             │                                  │
             │         [   Go now   ]           │
             │         [  Stay here ]           │
             └──────────────────────────────────┘
```

Centred over the whole viewport rather than inside the player, so it is seen however far down
the page you have scrolled. If the player was fullscreen it is dropped out of fullscreen first,
because a fullscreen iframe sits above everything else.

The countdown returns you to the feed **as a full page visit**, carrying the filter and channel
you left it on, so a video just marked watched is gone from an unwatched list rather than
lingering in a cached grid.

Every way out of it: "Stay here", "Go now", the panel's own buttons, clicking the backdrop, or
Escape. Its length is `calm-tube.player.countdown_seconds`.

Leaving is automatic; arriving anywhere new never is.

A video opened from the videos page (`?from=videos`) returns there instead of to the feed.

### The celebration

A video still to watch on your reading list (see Screen 6) ends in a celebration instead of
the countdown, wherever it was opened from:

```
             ┌────────────────────────────────────────┐
             │                                        │
             │                   🎉                   │
             │   Nice one, that's one off the list!   │
             │                                        │
             │    <the reading list item's title>     │
             │                                        │
             │   Marked as watched. It's off your     │
             │   videos page.                         │
             │          [ Back to videos ]            │
             │          [      Close     ]            │
             │                                        │
             └────────────────────────────────────────┘
```

It counts as finished at the real end, at the channel's outro, or once it passes
`calm-tube.reading_list.finished_at_percent` (95%), since the last few percent are usually
credits. Nothing leaves the page by itself.

Finishing it is what marks it: as the celebration opens, the item is set to 90% in Personal
Assistant without a click, once per viewing ("Marking it as watched in Personal Assistant…"
while it waits). That is as far as anything but Personal Assistant may take an item — it alone
completes them — and at 90% the row is plainly finished, ready for you to complete it there.
Success says so and the card leaves the videos page; failure says so, the card stays, and
**Try again** sends it once more. **Close**, the backdrop or Escape closes it.

### Watch states

| State | Behaviour |
| --- | --- |
| Initial | Player renders with `autoplay=0`; you press play |
| Already watched | The action button reads "Mark as unwatched"; a subtle "watched 2 days ago" line appears |
| Embed blocked (error 101/150) | The player is replaced by a panel: "This video can't be embedded. [Open on YouTube ↗]" |
| Video unavailable (error 100 / `unavailable_at` set) | "This video is no longer available on YouTube." The archived title, description and thumbnail still display — the archive outlives the source |
| Missing duration | The metadata line simply omits it |
| Upcoming/live reached by direct URL | Renders normally with a plain note ("Scheduled for 14 March"); these are not linked from the feed |

---

## Screen 3 — Channels (`/channels`)

Management and the add form on one page.

```
┌──────────────────────────────────────────────────────────────────────────────┐
│  Channels                                                 [ ⟳ Refresh all ]  │
│                                                                              │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ Add a channel                                                          │  │
│  │ ┌──────────────────────────────────────────────────┐  ┌─────────────┐  │  │
│  │ │ @handle, channel URL, or channel ID              │  │     Add     │  │  │
│  │ └──────────────────────────────────────────────────┘  └─────────────┘  │  │
│  │ Paste any YouTube channel link, an @handle, or a link to one of        │  │
│  │ its videos.                                                            │  │
│  └────────────────────────────────────────────────────────────────────────┘  │
│                                                                              │
│  4 channels · 3 enabled                                                      │
│                                                                              │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ ◉  Practical Engineering                              143 videos       │  │
│  │    @PracticalEngineering · refreshed 14 min ago                        │  │
│  │                                    [●─ enabled]  [ ⟳ ]  [ Edit ] [ ⋯ ] │  │
│  ├────────────────────────────────────────────────────────────────────────┤  │
│  │ ◉  Applied Science                                     88 videos       │  │
│  │    @AppliedScience · refreshed 14 min ago                              │  │
│  │                                    [●─ enabled]  [ ⟳ ]  [ Edit ] [ ⋯ ] │  │
│  ├────────────────────────────────────────────────────────────────────────┤  │
│  │ ◉  Some Channel                                        12 videos       │  │
│  │    ⚠ Last refresh failed — couldn't reach the feed (2 hours ago)       │  │
│  │                                    [●─ enabled]  [ ⟳ ]  [ Edit ] [ ⋯ ] │  │
│  ├────────────────────────────────────────────────────────────────────────┤  │
│  │ ◌  Old Channel (disabled)                              31 videos       │  │
│  │    Hidden from your feed, not refreshed                                │  │
│  │                                   [─○ disabled]  [ ⟳ ]  [ Edit ] [ ⋯ ] │  │
│  └────────────────────────────────────────────────────────────────────────┘  │
└──────────────────────────────────────────────────────────────────────────────┘
```

Each row shows the archived avatar, the display name — a link to that channel's own page —
the video count, the handle, any non-normal playback speed, and either the last refresh time
or the error from the last attempt.

Disabled rows are dimmed and say so. `[ ⟳ ]` refreshes that channel alone, including a disabled
one: disabling stops the scheduled sweep touching it, but asking for it directly is still an
answer. `[ ⋯ ]` opens a small menu — **Edit**, **Disable** / **Enable**, and, after a separator,
the only destructive item in the app, **Delete**. A channel in a group shows the group's name
on its row.

### Channels you've stopped watching

Between the add form and the list, a quiet section appears only when there is something in it:
**"Nothing watched from these in 90 days"**, each channel with **Keep** and **Disable** (the
same reversible disable as the row's menu). The window is `calm-tube.channels.dormant_after_days`.
It is `Channel::scopeDormant()`: enabled and followed channels, followed for longer than the
window, that published a viewable video in it (a channel that posted nothing is quiet, not
unwatched), and that you watched nothing from in it.

**Keep** sets `channels.dormant_kept_at` and silences that channel for one whole window. If by
then you have still watched nothing from it, it is listed again: a keep is "ask me again
later", not "never ask".

This is the one kind of suggestion that fits rule 3, because it only ever suggests following
**less**. It is never shown on the feed, and it carries no count or badge.

### Adding a channel

One text input accepting every form listed in
[05-youtube-integration.md](05-youtube-integration.md#channel-resolution). On submit:

1. Validate not empty, `max:255`.
2. `ChannelResolver::parse()` — bad shape fails here, with no network call.
3. Pre-check `youtube_channel_id` for a duplicate.
4. `ChannelResolver::resolve()` — one API call.
5. Create the channel, archive its avatar, and immediately run a first refresh.
6. Toast: "Added Practical Engineering — 15 videos imported."

**Adding runs a refresh straight away**, so the feed is never empty after adding a channel.

### Add-form errors

| Cause | Message |
| --- | --- |
| Unparseable input | "That doesn't look like a YouTube channel. Try an @handle, a channel URL, or a link to one of its videos." |
| Already added | "You already follow **Practical Engineering**." with a link to its page |
| Already added but disabled | "**Old Channel** is already added but disabled. [Enable it]" |
| Not found (valid shape, no such channel) | "No channel found for `@thisdoesntexist`." |
| Legacy `/c/` URL | "YouTube's old /c/ links can't be resolved automatically. Open the channel and copy its @handle, or paste a link to one of its videos." |
| No API key | "Adding a channel needs a YouTube API key. Add `YOUTUBE_API_KEY` to `.env`, or paste a full `/channel/UC…` URL, which works without one." |
| Quota exceeded | "YouTube's API quota is used up for today. Try again after it resets (midnight Pacific)." |
| Network failure | "Couldn't reach YouTube. Check your connection and try again." |

Validation errors render inline under the field via Flux; success and failure of the
*network* steps use toasts.

### Edit (modal)

```
        ┌──────────────────────────────────────────────┐
        │  Edit channel                           [×]  │
        │                                              │
        │  Your name for it                            │
        │  ┌────────────────────────────────────────┐  │
        │  │ Practical Engineering                  │  │
        │  └────────────────────────────────────────┘  │
        │  Leave it empty to use the name YouTube      │
        │  gives it.                                   │
        │                                              │
        │  Playback speed                              │
        │  ┌────────────────────────────────────────┐  │
        │  │ Normal speed                         ▾ │  │
        │  └────────────────────────────────────────┘  │
        │                                              │
        │                     [ Cancel ]  [ Save ]     │
        └──────────────────────────────────────────────┘
```

Two things, both about how the channel appears to you: nothing here is sent to YouTube. An
emptied name field means "go back to what YouTube calls it", so it is stored as null rather
than an empty string. Speed is the same setting the watch page writes, offered here too
because the list is where you think about a channel as a whole.

**Muted words** (added later): a textarea, one word or phrase a line; see
[Muted words](#muted-words).

**Summarize descriptions** (added later): a checkbox, off by default, that switches on the
watch page's two-sentence AI summary for this channel's videos. Opt-in per channel because in
production each summary is a paid model call.

**Save new videos for later** (added later): a checkbox, off by default. When on, every video a
refresh or backfill first stores from this channel goes straight onto the feed's Saved tab
(`NewVideoSaver`, run after Shorts detection, so a Short never carries the flag). It only ever
acts on videos as they arrive: switching it on moves nothing already here, switching it off
unsaves nothing, and a video taken off Saved by hand stays off. Sample limits, snoozing and
muted words still decide whether a saved video reaches the feed at all.

**Group** (added later): a channel can be in at most one channel group ("Learning", "Unwind").
The select lists the groups there are, "No group", and "A new group…", which asks for a name.
A group nobody is in any more is deleted when the editor saves, so the feed's filter never
offers an empty one. The modal also carries the finish-early, sample-limit and weekly-pick
settings described under [Sampling a noisy channel](#sampling-a-noisy-channel).

Enabling and disabling is not in this modal — it is a single click in the row's menu, and
putting it behind a Save button would make a reversible act feel like a commitment.

### Delete (confirmation modal)

```
        ┌──────────────────────────────────────────────┐
        │  Delete Practical Engineering?           [×] │
        │                                              │
        │  This permanently deletes:                   │
        │    · 143 archived videos                     │
        │    · 87 marked as watched                    │
        │    · 143 archived thumbnails                 │
        │                                              │
        │  Archived titles and thumbnails can't be      │
        │  recovered — YouTube may have changed them.  │
        │                                              │
        │  To stop following without losing anything,  │
        │  disable the channel instead.                │
        │                                              │
        │     [ Cancel ]  [ Disable ]  [ Delete ]      │
        └──────────────────────────────────────────────┘
```

Counts are real queries, not estimates: the total archived and how many of those you had
marked as watched, both emphasised in the sentence so the size of the loss is impossible to
skim past. **Disable instead** is offered on the same row, and is absent when the channel is
already disabled. `[ Delete permanently ]` is the danger variant and is the only control in
the app that isn't reversible.

---

## What a refresh reports

`RefreshResult` carries two counts because they answer different questions. `newVideos` is how
much the **archive** grew and is what `refresh_runs` records. `reachedFeed` is how many of those
you will actually **see**.

Only the second belongs in front of a person. On a Shorts heavy channel a refresh routinely
stores several videos and surfaces none of them, and "2 new videos" above an unchanged feed
reads as a bug in the app rather than as the app working exactly as designed.

`RefreshResult::summary()` is the single phrasing, used by every screen that reports a refresh
so they cannot drift apart:

> No new videos. 22 other uploads were Shorts or held back.

---

## Keeping the feed current without a scheduler

Nothing in this app is queued. `RefreshChannel` is not a `ShouldQueue` and is always
`dispatchSync()`d, so there is no worker to keep alive and the `jobs` table is never written
to. The manual refresh buttons always work.

The scheduler (`php artisan schedule:work`) is therefore optional, and on a local machine it
is usually not running. So opening a feed nobody has refreshed for
`calm-tube.refresh.auto_after_hours` refreshes it — through `wire:init`, **after** the grid has
rendered, so the page is on screen and usable while it runs. Opening the app is the trigger,
which is the one event a local app can rely on.

**What it finds is announced, not inserted.** Videos created after the page opened are held
behind a "12 new videos arrived while you were away — Show them" line, and only appear when you
ask. A grid that reshuffles under your cursor while you are reading it is precisely the feed
behaviour this app exists to avoid: leaving is automatic, arriving somewhere new is always your
click. Pressing **Refresh all** yourself holds nothing back — you asked, so you see the result.

Its refresh runs are recorded with the `stale` trigger, so the history says which refreshes
nobody asked for. Set the window to 0 to turn it off.

---

## Sampling a noisy channel

Some channels publish one substantial piece and a dozen offcuts of it in a single day.
Following them means either drowning or unfollowing, and both lose you the good one.

`channels.sample_limit` keeps the **longest few uploads of each day** and sets the rest aside.
Null — the default for every channel — means everything reaches the feed as before.

**Length is the whole of the rule.** On the channels this exists for it separates the talk
from the clips cut out of it almost perfectly, it needs no model and no history of what you
like, and it fits in one sentence. It is worth nothing on a channel whose uploads are all much
the same length, which is exactly why it is off unless you turn it on.

The unit is the **publication day**, not the refresh that found them: refreshes are an
implementation detail, days are not, and a day gives the same answer however many times it is
recalculated. Raising the limit brings videos straight back; clearing it returns everything.

**A day is recalculated from scratch every time it is touched.** A longer video arriving in the
evening takes its place among the keepers and the shortest of them drops out, because the rule
is "the longest few this channel published that day" and not "the first few we happened to
see". The day is not over until it is over.

The exception is anything you have **watched or started**: `scopeTouched()`. Those are never
set aside, and one that was set aside before you went and watched it on the channel page comes
back. A rule that recalculates must not take back a video you had already opened.

A video whose duration is unknown is **never** set aside. The API may not have answered yet,
and dropping a video because we could not measure it is the one outcome this must not produce.
`calm:sample` re-applies the rule once `calm:enrich` has filled those durations in.

**Nothing is deleted or hidden.** `sampled_out_at` is checked by `scopeInFeed()` and
deliberately *not* by `scopeViewable()`, so a set-aside video stays on its channel page, has
its own filter tab there, and is one click away. The feed says what the rule did rather than
quietly dropping things: how many videos published **this week** (since Monday) the limits set
aside, with a link to the channels. This week rather than all time, because it is the pool a
weekly channel is still to be picked from and it shows how hard the limits are filtering now.

### Muted words

Some channels mix what you came for with things you never want: "reacts", "LIVE", "podcast
clip", or "#shorts" in the title of a Short that slipped past the probe. **Muted words** in the
channel editor takes one word or phrase a line (`channels.muted_words`, a JSON list). A video
whose **archived** title contains any of them, case-insensitively and anywhere in it, is set
aside with `videos.muted_at` (`App\Services\ChannelMuter`). No model is involved, and it only
ever reduces.

- Like `sampled_out_at`, `muted_at` is excluded by `scopeInFeed()` and not by
  `scopeViewable()`: a muted video stays on its channel page under its own **Muted** tab.
- It is applied as a refresh stores new videos (before the sample limit, from
  `ChannelSampler::applyTo()`), and to everything the channel holds whenever the editor saves,
  so taking a word off the list brings its videos straight back.
- A video you have watched or started (`scopeTouched()`) is never muted.
- A muted video takes no place under a sample limit: muting clears its `sampled_out_at`, and the
  daily and weekly limits only count unmuted videos.
- The feed says what it did in one line, under sampling's: "Muted words set aside 3 videos
  published this week." with a link to the channels. The two counts come from one query.

### Snoozing a channel

**Snooze** (video card, the channel list's menu, the channel page) is for a channel you
don't want to hear from *right now*. What is already in the feed stays. Anything the channel
publishes over the next `calm-tube.feed.snooze_days` (7) is still archived but stamped
`videos.snoozed_at`, which `scopeInFeed()` excludes (and the sample limits ignore), so it
never reaches the feed or takes a place under a limit. Like set-aside videos it stays on the
channel page, with its own "Snoozed" tab there. That stays true after the snooze
ends, including for a video from the snoozed window that a later refresh only just found:
the window is kept on the channel (`snoozed_from`, `snoozed_until`) and checked when a video
is created. Refreshes carry on as normal throughout, so nothing about the archive changes.
"Wake up" ends it early. Snoozing again extends it from now.

### Picking a channel's week

For a channel where even one or two a day is too many, `channels.sample_period = week` changes
what the limit counts. Uploads are **held** (`sampled_out_at`) for the whole week, Monday to
Sunday. The week closes at 02:00 on Monday (`calm-tube.weekly.closes_at_hour`, app timezone),
clear of everything else the server does at midnight, and the first refresh after that puts it
to the local model (`WeeklyPicks`, `App\Ai\Agents\WeeklyPicker`) with:

- `channels.sample_note`: what you want from the channel, in your words;
- the titles you finished, started but abandoned, and hid from it;
- the week's uploads, numbered, with length, title and a trimmed description.

It chooses **up to** the limit, fewer or none when the rest are weak. Picks are released with a
one-sentence `videos.pick_reason`; the rest stay set aside. The decision is written to
`channel_digests` once, so a week is never picked over twice and nothing changes under you.
Videos you opened that week count against its budget and are never held.

**Degrades, never blocks.** With Ollama not running, the week stays held and the next refresh
asks again; after `calm-tube.weekly.grace_days` the longest are kept instead. Only the most
recently closed week is ever put to the model. Older weeks, like a whole history when a
channel is first switched to weekly, are settled by length without asking.

---

## Screen 4 — Channel page (`/channels/{channel}`)

```
┌──────────────────────────────────────────────────────────────────────────────┐
│  ← Channels                                                                  │
│                                                                              │
│    ◉    Practical Engineering                                                │
│         @PracticalEngineering · 143 videos · 56 unwatched                    │
│         Refreshed 14 minutes ago                                             │
│                                                                              │
│         [ ⟳ Refresh ]  [ Open on YouTube ↗ ]                                │
│                                                                              │
│  [ All | Unwatched ]                                                         │
│                                                                              │
│  ┌────────────────────┐  ┌────────────────────┐  ┌────────────────────┐      │
│  │     thumbnail      │  │     thumbnail      │  │     thumbnail      │      │
│  └────────────────────┘  └────────────────────┘  └────────────────────┘      │
│   ... same cards as the feed ...                                             │
│                                                                              │
│                        [ ← Previous ]   [ Next → ]                           │
└──────────────────────────────────────────────────────────────────────────────┘
```

Identical card component and pagination as the feed, scoped to one channel, and the browser
tab takes the channel's name. Editing and deleting stay on the list, where they sit beside
every other channel; this page is for reading, not administration.

Disabled channels still have a working page — you can browse the archive of a channel you've
stopped following. That is why the query behind it is `scopeViewable()` rather than
`scopeInFeed()`: same rules about Shorts, hidden, unavailable and live videos, no rule about
whether you still follow the channel.

**Empty state:** "No videos yet. `[ ⟳ Refresh this channel ]`" — or, when the last refresh
failed, the error and its timestamp instead.

---

## Screen 5 — Music (`/music`)

Long music videos to put on in the background — hour-long mixes that are really audio over a
still picture. They are kept apart from everything else: a mix is added by hand, one link at a
time, never belongs to a followed channel, and never reaches the feed.

- **Adding.** Paste any video link the channel form understands (watch, `youtu.be`, embed,
  live, Shorts, or a watch link inside a playlist) or a bare video id. The title, author and
  thumbnail come from YouTube's keyless oEmbed endpoint and are archived once, like a video's.
  oEmbed also refuses a video that cannot be embedded, so nothing unplayable is ever added. The
  length comes from `videos.list` when there is a key, otherwise from the player on first play.
- **Playing.** One `YT.Player` for the whole page, moved to whichever card you press play on,
  so two mixes never play at once. It replaces that card's thumbnail and stays visible — the
  API terms forbid a hidden or audio-only player, and a mix's picture is all it shows anyway.
  Under each card: play/pause, start again, a click-to-jump progress bar, and the time.
- **Remembering.** Position is saved every 10 seconds, on pause, on leaving the page and when
  switching mixes; pressing play carries on from there.
- **Looping.** A mix that ends starts again. Background music that runs out is a silence you
  have to notice; nothing else is ever chosen for you.
- **Leaving** the page stops the music (and keeps your place). Space plays or pauses the last
  mix you played.

## Screen 6 — Videos (`/videos`)

The YouTube videos on Personal Assistant's reading list, which is mostly articles: clearing its
videos here is an easy way into the backlog.

- **Reading the list.** Personal Assistant's existing API, as it is:
  `GET /api/readingList/{identifier}/{token}` for the list, and
  `PATCH /api/readingList/{identifier}/{token}/{item}` with `percent_complete` (0–99) to write
  progress back. The address, identifier and token are `services.reading_list` in config.
- **Which items.** Only links to a video: `youtube.com/watch`, `youtu.be` and `/live`. Shorts
  are excluded (Calm Tube's rule, not the list's), and so is any item at 90% or more, which is
  done as far as this page is concerned. A video that turns out to be a Short once archived is
  left out too.
- **Time left.** The heading reads `Videos · 1:25 left`: the same figure as the feed's, the sum
  of each archived video's card time (channel speed applied, outro left off, only what is left
  of one you are part way through). A video listed twice counts once; one already watched here,
  or not archived yet, counts nothing. Nothing to add up, and it is left off.
- **Each card.** The reading list item's own title, the video's archived thumbnail and the
  time it takes to watch, its category, and its progress on the list. Clicking plays it in the
  ordinary watch page. In the list's own order, which is its priority.
- **The copy.** The list is kept in `reading_list_items`, so the page works when Personal
  Assistant does not answer, with "Last updated …" beside the **Refresh** button. It is
  refreshed by `calm:reading-list` once a day, when the page is opened and the copy is more
  than a day old (after it has rendered, through `wire:init`), and whenever Refresh is pressed.
  A failed refresh says so and leaves the copy as it was.
- **Unfollowed channels.** A reading list video archived the first time it is seen, like any
  other, needs the Data API to learn its channel. A channel you do not follow is archived with
  it as **unfollowed** (`is_followed = false`, `is_enabled = false`): never refreshed, never in
  the feed, and not on the channels page. Adding that channel from the channels page later
  follows it. Without an API key the card offers YouTube instead, until a key is set.

## Screen 7 — Courses (`/courses`)

Every course on Personal Assistant's reading list in one place, so spare time goes on them.

- **Which items.** Those whose `category` is `Course`, compared case-insensitively and trimmed
  (`course` and ` Course ` count; `Courses` does not). They are usually ordinary websites, so
  nothing is embedded or played.
- **Pick up where you left off.** The page leads with one course, given room: the course in
  progress you last updated, or with nothing started, the first one waiting ("Ready when you
  are"). It has a large progress ring, how long is left of the estimate, when you last moved
  it on, where you are up to, the notes, **Continue** (or **Start the course**) and **Update
  progress**. A quiet line under it says how many courses are on the go, roughly how long is
  left across them and how many are finished.
- **Also on the go / Up next.** The other courses in progress, then the ones not started, as
  cards: a progress ring, "40% done · 3 h 54 m left of 6 h 30 m", the bookmark if you saved
  one, the notes clamped to three lines with More / Less, **Continue** or **Start**, and
  **Update progress**. The duration comes from `estimated_duration`, which Personal Assistant
  keeps in **minutes**.
- **Notes.** Personal Assistant keeps them as rich-text HTML. `App\Support\ReadingListNotes`
  takes the text out (paragraphs and line breaks become new lines, list items get a bullet, a
  link keeps its address beside its words, scripts and styles are dropped), escapes it, and
  adds back only line breaks and links to http(s) addresses. None of the original markup is
  ever output.
- **Update progress.** A modal with a ring that follows a 0–99% slider, quick 25 / 50 / 75 /
  Finished (the done mark, 90%) chips, **Where you are up to** and **Link to that lesson**.
  The percentage is sent to Personal Assistant (which only takes 0–99 and completes an item
  itself) and kept here once it has; if it does not take it, the bookmark is still saved and
  the page says so. The link and note are Calm Tube's own: **Continue** opens the saved
  lesson instead of the course's front page (`rel="noopener"`, new tab). Only offered once
  Personal Assistant is set up.
- **Order.** Courses in progress first, the one you last updated leading, then Personal
  Assistant's priority (`important × urgent`), then the list's own order. Anything at 90% or
  more goes in a **Finished** group, collapsed until you open it.
- **The copy.** Kept in `reading_list_courses`, filled by the same fetch as the videos page,
  so the two share the daily refresh, the refresh on opening a stale copy and the **Refresh**
  button (`App\Livewire\ReadingListPage`). When Personal Assistant does not answer, the line
  beside Refresh reads "Last updated 3 hours ago (couldn't reach Personal Assistant)" and the
  courses stay as they were. With none, the page says "No courses in your reading list."

## Screen 8 — History (`/history`)

What you actually watched, looking backwards only. A plain link in the sidebar; never on the
feed, and no count or badge anywhere.

**By day** (the default): watched videos, `watched_at DESC`, from every channel including
disabled ones, as the feed's `video-card`s with its pager and `feed.per_page`. Each page is
grouped under "Today", "Yesterday", or the date ("Tuesday 24 Nov", with the year once it is
not this one), in the app timezone. Un-watching a card here (for something marked by mistake)
takes it off the list: the card dispatches `video-unwatched`, which only this page listens for.

**By month** (`?view=months`): for each month you watched anything in, newest first, the number
of videos, their total length, and the three channels you watched most. The total is each
video's **length**, not the time it took at your channel's speed, and the page says so.
Months are counted in the app timezone.

Strictly retrospective and neutral: no streaks, goals, targets, comparisons with last month or
encouragement. It describes; it never nudges. And, as everywhere, nothing here suggests a
video: no "watch again", no "more from this channel".

## Settings → Health (`/settings/health`)

A read-only list, one line per dependency, each marked ok, not ok, or (where there is nothing
to judge yet) neither, with a plain sentence and a timestamp where one is known: refreshes,
channels (naming any failing, or not refreshed for `health.stale_after_hours`), the RSS feed
versus the uploads-playlist fallback, the API key, quota used today out of the limit, Shorts
detection, AI provider and model, the last weekly pick, the reading list's last sync, and
backups. See [02-architecture.md](02-architecture.md#error-handling-and-degradation).

It has no buttons of its own: it links to "Refresh all" on the feed and the channels page. It
is linked from the settings navigation only, with no badge or count anywhere else.

## Screen 9 — Search (`/search`)

Getting something back out of the archive: "that video about bridge foundations". Reached
from the sidebar.

- A search box (`q`, a `#[Url]` property, so `/search?q=bridge+clay` is linkable) and the same
  channel dropdown as the feed (`channel`, also `#[Url]`). Changing either goes back to page 1.
- It searches the **archived** title and description of every viewable video
  (`Video::scopeViewable()`: no Shorts, nothing hidden, unavailable, live or upcoming) from
  every channel in the archive, including disabled ones and ones kept only for the reading list.
  Sampled-out and snoozed videos are found too: they are archived, just not in the feed.
- Every word must appear, in the title, the description or one of your notes on the video. `LIKE` with `!` as the escape
  character, so `%` and `_` in a query are literal, on SQLite and MySQL alike. No full-text
  index; at this size it isn't needed.
- Results are the feed's `video-card`s in the same grid and pager, `published_at DESC` and
  `feed.per_page` to a page. **No relevance ranking**: rule 3 says the app never works out an
  order for you.
- Nothing typed, nothing listed: this is not another feed. No match reads "Nothing in your
  archive matches 'x'." and never suggests looking on YouTube.
- `/` focuses the search box.

## Image routes

```php
final class ThumbnailController extends Controller
{
    public function __invoke(Video $video): Response|RedirectResponse
    {
        if ($video->thumbnail_path && Storage::disk(...)->exists($video->thumbnail_path)) {
            return response()->file(..., [
                'Cache-Control' => 'public, max-age=31536000, immutable',
            ]);
        }

        return $video->thumbnail_url
            ? redirect()->away($video->thumbnail_url)
            : response()->file(public_path('images/thumbnail-placeholder.svg'));
    }
}
```

Three deliberate choices:

1. **A route, not `storage:link`.** `php artisan storage:link` needs Developer Mode or an
   admin shell on Windows and fails confusingly when it doesn't. A route sidesteps symlinks
   entirely.
2. **`immutable` caching.** Archived images never change, so the browser should never re-ask.
3. **Graceful fallback.** A failed download redirects to YouTube's CDN rather than showing a
   broken image; the next refresh retries the archive.

`AvatarController` is the same shape for `Channel`.

---

## Design language

Tailwind v4 and Flux Free only, staying with the starter kit's existing look.

- **Palette:** the starter kit's neutrals, light and dark both supported via the existing
  appearance setting. One accent colour, used only for focus rings and primary buttons.
- **Density:** generous whitespace, `max-w-7xl` container. The grid should feel underfilled
  rather than packed.
- **Motion:** none beyond Flux defaults and `wire:loading` opacity. No skeleton shimmer, no
  card hover-zoom, nothing that draws the eye.
- **Dates:** `->diffForHumans()` coarsely — "3 days ago", "last week". Never "4 minutes ago"
  on a video card; recency should not read as urgency.
- **Counts:** total library counts are fine ("143 videos"). Unwatched counts appear on the
  channel page only, never as a badge in the nav — a number that grows in the corner of the
  screen is a notification by another name.
- **`wire:navigate`** on all internal links for snappy transitions without a JS framework.
- **On the home screen:** `public/manifest.webmanifest` (linked from `partials/head`, with
  `theme-color` for light and dark and the Apple meta tags) lets a phone add Calm Tube as an
  icon that opens full screen on `/feed`. The icons are made from `favicon.svg`, one of them
  maskable. There is deliberately no service worker: no offline mode and no push
  notifications. Links that leave the app ("Open on YouTube", `target="_blank"`) still open
  outside it.

## Keyboard

Kept minimal: `g f` → feed, `g c` → channels, `/` focuses whatever this page's one text
control is (the channel filter on the feed, the add form on the channels page, the search box
on the search page), `?` opens a list of the shortcuts that work on the current page, and `Esc`
closes any modal (Flux default). On the music page `Space` plays or pauses the last mix you
played. No j/k card-by-card navigation — that's a scrolling-speed
feature, and speed isn't the goal.

The watch page adds player keys on top: `Space`/`k` play–pause, `←`/`→` seek by
`player.seek_seconds`, `f` fullscreen, `m` mute, and `<`/`>` (Shift+, and Shift+.) slower and
faster through `player.playback_rates`, saved on the channel like the speed select. They live in the page's own `@script`, torn
down on `livewire:navigating`, and they return the focus to the page whenever the iframe takes
it, since keys pressed inside a cross-origin player never reach the document. The key after
`g` is consumed by the global handler, so `g f` cannot also toggle fullscreen.

The handler lives in `partials/keyboard.blade.php`, included by the layout and bound to the
document, which survives `wire:navigate`; a `window` flag stops a second visit stacking
another set of listeners. `g` waits 1.5 seconds for its destination and then forgets it, so a
stray press cannot hijack whatever you type a minute later. Every shortcut is ignored while
the focus is in a field.
