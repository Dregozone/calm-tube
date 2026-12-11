# 03 — Data Model

SQLite locally, MySQL in production. It started as three tables; the app's own tables are
now `channels`, `videos`, `refresh_runs`, `channel_digests`, `mixes`, `reading_list_items`,
`reading_list_courses`, `video_notes` and `archived_images`. Existing starter-kit tables (`users`, `sessions`,
`cache`, `jobs`, `passkeys`) are untouched.

```
channels ──< videos
    │           │
    └──< refresh_runs
```

## `channels`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | integer PK | no | — | |
| `youtube_channel_id` | string(32) | no | — | Canonical `UC…` ID. **Unique.** |
| `title` | string | no | — | Canonical name from YouTube, refreshed on demand |
| `custom_name` | string | yes | null | Your override; displayed everywhere when set |
| `handle` | string(64) | yes | null | `@handle` if known, for display and links |
| `avatar_url` | string | yes | null | Source URL, fallback if the local file is missing |
| `avatar_path` | string | yes | null | Archived file, relative to the configured disk |
| `uploads_playlist_id` | string(32) | yes | null | Stored for possible future backfill; unused |
| `is_enabled` | boolean | no | `true` | Disabled channels are not refreshed and not shown in the feed |
| `is_followed` | boolean | no | `true` | False for a channel archived only because a reading list video came from it: also disabled, and left off the channels page |
| `channel_group_id` | FK → channel_groups | yes | null | The one group it is in, if any. Null on delete of the group |
| `dormant_kept_at` | timestamp | yes | null | "Keep" on the channels page's stopped-watching list: not listed again for one window |
| `playback_rate` | float | yes | `null` | Speed every video from this channel plays at; null is normal |
| `outro_seconds` | smallint | yes | `null` | Length of the plug that ends every upload; the video counts as finished that many seconds early. Null plays to the end |
| `sample_limit` | integer | yes | `null` | Uploads a day that reach the feed; null is all of them |
| `muted_words` | text (JSON list) | yes | `null` | Words or phrases never wanted from this channel; matched case-insensitively against archived titles |
| `summarizes_descriptions` | boolean | no | `false` | The watch page asks the AI model for a two-sentence summary of each video's description. Factory state `summarizingDescriptions()` |
| `saves_new_videos_for_later` | boolean | no | `false` | Each video a refresh or backfill first stores from this channel gets `saved_for_later_at` set, Shorts excepted, so it lands on the feed's Saved tab. Never applied to videos already stored. Factory state `savingNewVideosForLater()` |
| `feed_etag` | string | yes | null | For conditional RSS requests |
| `feed_last_modified` | string | yes | null | For conditional RSS requests |
| `last_refreshed_at` | timestamp | yes | null | Last **successful** refresh |
| `last_refresh_error` | text | yes | null | Non-null means the last attempt failed |
| `created_at` / `updated_at` | timestamps | yes | — | |

**Indexes**

- `unique(youtube_channel_id)` — the duplicate guard; the "already added" error comes from a
  pre-check, but the constraint is the real one.
- `index(is_enabled)` — the feed and refresh both filter on it.

**Accessor:** `display_name` returns `custom_name ?? title`. Nothing in the UI reads `title`
directly.

## `videos`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | integer PK | no | — | |
| `channel_id` | FK → channels | no | — | `cascadeOnDelete` |
| `youtube_video_id` | string(16) | no | — | The 11-char ID. **Unique.** Also the route key |
| `title` | string | no | — | **Archived at first ingest. Never updated.** |
| `description` | text | yes | null | Archived at first ingest. Never updated |
| `description_summary` | text | yes | null | The AI model's two-sentence summary of the description, on opted-in channels. Written once; the description itself is untouched |
| `summarized_at` | timestamp | yes | null | When the model answered, even with nothing usable. Set means never ask again |
| `published_at` | timestamp | no | — | From the feed's `<published>` |
| `duration_seconds` | integer | yes | null | Null = unknown (no API key, quota, or live) |
| `resume_seconds` | integer | yes | null | How far in you got; null means not started, or finished |
| `sampled_out_at` | timestamp | yes | null | Held back by the channel's sample limit; still archived |
| `muted_at` | timestamp | yes | null | Set aside for a muted word in its archived title; excluded by `scopeInFeed()`, not `scopeViewable()`. Factory state `muted()` |
| `saved_for_later_at` | timestamp | yes | null | Saved from the watch page, or on arrival from a channel with `saves_new_videos_for_later`: off the feed's Unwatched tab, on its All and Saved tabs. Cleared when watched or hidden |
| `on_reading_list_at` | timestamp | yes | null | Set once the video has been on the reading list, and never cleared: it is the videos page's from then on, never in the feed and never counted by a sample limit |
| `thumbnail_url` | string | yes | null | Source URL; fallback when no local file |
| `thumbnail_path` | string | yes | null | Archived file, relative to the configured disk |
| `is_short` | boolean | yes | null | Null = not yet determined. Once set, never re-checked |
| `live_status` | string(16) | no | `'none'` | `none` / `live` / `upcoming` |
| `scheduled_start_at` | timestamp | yes | null | Premieres and scheduled streams |
| `streamed_at` | timestamp | yes | null | When a finished stream (or premiere) went live; the card shows "Was live". Factory state `streamed()` |
| `watched_at` | timestamp | yes | null | Null = unwatched. Stores *when*, not just whether |
| `hidden_at` | timestamp | yes | null | Null = visible |
| `unavailable_at` | timestamp | yes | null | Deleted / private / region-blocked |
| `not_embeddable_at` | timestamp | yes | null | On YouTube but its player won't show it here: embedding off, age restricted, or blocked in `calm-tube.availability.region`. Still in the feed; the card shows "Can't play here". Set and cleared by `calm:enrich` and the watch page's player. Factory state `notEmbeddable()` |
| `enriched_at` | timestamp | yes | null | Null = `videos.list` data still missing |
| `created_at` / `updated_at` | timestamps | yes | — | `created_at` is "when Calm Tube first saw it" |

**Indexes**

```php
$table->unique('youtube_video_id');
$table->index('published_at');                      // feed ordering
$table->index(['channel_id', 'published_at']);      // channel page
$table->index(['is_short', 'live_status', 'hidden_at', 'published_at']); // the feed filter
$table->index('watched_at');                        // unwatched filter
$table->index('enriched_at');                       // calm:enrich sweep
```

### Why `live_status` is a string, not an enum column

SQLite has no native enum; Laravel would emit a `varchar` with a check constraint that is
painful to alter. A plain string cast to a PHP enum gives the same type safety in application
code:

```php
protected function casts(): array
{
    return [
        'live_status' => LiveStatus::class,   // enum LiveStatus: string { case None = 'none'; ... }
        'published_at' => 'datetime',
        'watched_at' => 'datetime',
        // ...
        'is_short' => 'boolean',
        'is_enabled' => 'boolean',
        'playback_rate' => 'float',
        'outro_seconds' => 'integer',
    ];
}
```

Enum cases use TitleCase per the project's PHP conventions: `None`, `Live`, `Upcoming`.

### Nullable timestamps instead of booleans

`watched_at`, `hidden_at`, `unavailable_at` and `enriched_at` are all nullable timestamps
rather than `is_watched` / `is_hidden` flags. Same query cost, but they answer "when" for free
— useful given nothing is ever pruned. Model accessors (`isWatched()`, `isHidden()`) keep call
sites readable.

### The feed scope

Every exclusion rule lives in one query scope, so there is exactly one definition of "what
belongs in the feed":

```php
public function scopeInFeed(Builder $query): void
{
    $query->whereNull('hidden_at')
        ->whereNull('unavailable_at')
        ->where('live_status', LiveStatus::None)
        ->where(fn ($q) => $q->where('is_short', false)->orWhereNull('is_short'))
        ->whereHas('channel', fn ($q) => $q->where('is_enabled', true));

// scopeViewable() is the same rules without the channel check. A channel page
// shows what it archived whether or not you still follow it; the feed is the
// stricter question, so inFeed() is viewable() plus an enabled channel.
}
```

Note the `is_short` clause: **null is treated as not-a-Short**, so a video whose detection
failed is shown rather than silently swallowed. The probe is what decides; an unknown never
hides something you wanted.

## `mixes`

Long music videos played from the music page. Standalone: no channel, never in the feed.

| Column | Type | Nullable | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint | no | | |
| `youtube_video_id` | string(11) | no | | Unique; the route key |
| `title` | string | no | | From oEmbed, archived once and never updated |
| `author_name` | string | yes | `null` | From oEmbed |
| `thumbnail_url` | string | yes | `null` | As oEmbed returned it |
| `thumbnail_path` | string | yes | `null` | Archived copy, served by `mixes.thumbnail` |
| `duration_seconds` | int | yes | `null` | From `videos.list` with a key, otherwise from the player on first play |
| `resume_seconds` | int | yes | `null` | Where playback got to |
| `last_played_at` | timestamp | yes | `null` | |

## `reading_list_items`

The YouTube videos on Personal Assistant's reading list, as it last answered. A copy, not an
archive: every successful refresh replaces it. The videos themselves are archived in `videos`.

| Column | Type | Nullable | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint | no | | |
| `reading_list_id` | bigint | no | | Personal Assistant's id, which progress is written back to. Unique |
| `youtube_video_id` | string(16) | no | | Indexed; joins to `videos.youtube_video_id` |
| `title` | string | no | | The reading list item's title, which is what the card shows |
| `url` | text | no | | As the list has it |
| `category` | string | yes | `null` | |
| `percent_complete` | tinyint | no | `0` | 90 and over is done, and off the videos page |
| `position` | int | no | `0` | The list's own order |

## `reading_list_courses`

The courses on Personal Assistant's reading list (category `Course`, compared
case-insensitively and trimmed), as it last answered. Filled by the same refresh as
`reading_list_items`, and replaced the same way.

| Column | Type | Nullable | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint | no | | |
| `reading_list_id` | bigint | no | | Personal Assistant's id. Unique |
| `title` | string | no | | |
| `url` | text | yes | `null` | Opened in a new tab |
| `notes` | text | yes | `null` | Rich-text HTML from Personal Assistant; shown as plain text by `App\Support\ReadingListNotes` |
| `resume_url` | text | yes | `null` | **Calm Tube's own.** The lesson you were on; Continue opens it instead of `url` |
| `resume_note` | string | yes | `null` | **Calm Tube's own.** Where you are up to, in your words |
| `progress_recorded_at` | timestamp | yes | `null` | **Calm Tube's own.** When you last updated progress here |
| `important` | tinyint | no | `0` | Priority is `important × urgent`, as in Personal Assistant |
| `urgent` | tinyint | no | `0` | |
| `estimated_minutes` | int | yes | `null` | Personal Assistant's `estimated_duration`, which is in minutes |
| `percent_complete` | tinyint | no | `0` | 90 and over is finished |
| `position` | int | no | `0` | The list's own order |

A refresh updates rows by `reading_list_id` and never writes the three columns marked as Calm
Tube's own, so they last as long as the course stays on the list.

When the reading list was last refreshed is kept in the cache
(`calm-tube.reading-list.refreshed_at`); a cleared cache only means the next visit refreshes it.

## `channel_groups`

A few names for sets of channels ("Learning", "Unwind"), so the feed can be narrowed to one.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | integer PK | no | |
| `name` | string(64) | no | **Unique** |
| `created_at` / `updated_at` | timestamps | yes | |

A channel is in at most one group (`channels.channel_group_id`). Deleting a group sets its
channels' `channel_group_id` to null; a group left with no channels is deleted when the channel
editor saves. `ChannelGroup` has a factory.

## `video_notes`

Your own notes on a video: what you took from it, not what the uploader said. Kept apart from
the archived metadata, which they never touch (rule 1). Several per video, oldest first
(`Video::notes()`).

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | integer PK | no | |
| `video_id` | FK → videos | no | Cascades with its video |
| `body` | text | no | Plain text, up to 5,000 characters |
| `at_seconds` | unsigned int | yes | The moment the note is about, shown as a timestamp that plays from there |
| `created_at`, `updated_at` | timestamp | yes | |

`Video::hasNotes()` drives the marker on a card; lists load it with `withExists('notes')` so a
grid asks once. `VideoNote` has a factory, with an `at($seconds)` state.

## `channel_digests`

One row per closed week of a channel sampled by the week: which videos it kept
(`picked_video_ids`, JSON), how they were chosen (`method`: the model, or by length when it
could not answer) and which `model` answered. Unique on `channel_id` + `week_starts_on`, so a
week is settled once. Cascades with its channel. See
[04-routes-and-ui.md](04-routes-and-ui.md#picking-a-channels-week).

## `archived_images`

The `images` disk. Each row is one archived thumbnail or avatar: its `path` (unique), the
image as base64 in `contents`, `mime_type` and `size`. Production's filesystem is wiped on
every deploy, so the archive lives in the database. Left out of the emailed backup, which
would otherwise be too large to send.

## `refresh_runs`

Powers the "last refreshed" timestamp, per-channel refresh history and error display without
reading logs.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | integer PK | no | |
| `channel_id` | FK → channels | yes | Null for a whole-app run summary |
| `trigger` | string(16) | no | `manual` / `scheduled` |
| `status` | string(16) | no | `running` / `ok` / `degraded` / `failed` |
| `new_videos_count` | integer | no | Default 0 |
| `error_message` | text | yes | |
| `started_at` | timestamp | no | |
| `finished_at` | timestamp | yes | Null while running |

**Indexes:** `index(['channel_id', 'started_at'])`, `index('started_at')`.

`degraded` means "the RSS half worked, the API half didn't" — quota exhausted, no key, or an
API error. It is the state that tells you durations are missing but nothing is lost.

**Growth:** hourly scheduled refreshes over 30 channels is ~260k rows/year, which is more
history than is useful. A `calm:prune-runs` command trims runs older than
`calm-tube.refresh.keep_runs_for_days` (30), scheduled Mondays at 05:00.
This is the one thing that *is* pruned — it's operational log data, not your archive.

## Relationships

```php
// Channel
public function videos(): HasMany;
public function refreshRuns(): HasMany;
public function latestVideo(): HasOne;          // ->latestOfMany('published_at')

// Video
public function channel(): BelongsTo;

// RefreshRun
public function channel(): BelongsTo;           // nullable
```

## Deletion behaviour

Deleting a channel **cascades** to its videos and refresh runs, dropping the archived
thumbnails with them (via a model event that unlinks files).

But deletion is deliberately *not* the primary action. The UI's main control is
**Disable**, which stops refreshes and removes the channel from the feed while keeping
everything. Hard delete sits behind a secondary path and a confirmation naming exact counts:

> Delete **Practical Engineering**? This permanently removes 143 archived videos (87 marked
> watched) and their thumbnails. To simply stop following it, disable it instead.

Rationale: the archive is the valuable part — those frozen titles and thumbnails cannot be
recovered from YouTube once re-titled. Disabling is reversible; deleting is not.

## Retention

Nothing in `channels` or `videos` is ever pruned. Watched and hidden videos are kept forever.

Scale check: 30 channels at ~100 uploads/year is 3,000 rows/year, so even a decade is 30k
rows — trivial for SQLite. Archived thumbnails at ~120 KB each are the real cost, roughly
**350 MB/year**, which is the deliberate price of the never-changing archive.

Two further reasons never to prune videos:

1. A pruned video still sitting in the RSS feed would be re-ingested and appear as new.
2. `watched_at` is the permanent record of what you've seen. Losing it means re-watching
   things by accident.

## Migrations in outline

Three migrations, generated with `php artisan make:migration --no-interaction`:

```
2026_XX_XX_000001_create_channels_table.php
2026_XX_XX_000002_create_videos_table.php
2026_XX_XX_000003_create_refresh_runs_table.php
```

```php
// create_channels_table
Schema::create('channels', function (Blueprint $table): void {
    $table->id();
    $table->string('youtube_channel_id', 32)->unique();
    $table->string('title');
    $table->string('custom_name')->nullable();
    $table->string('handle', 64)->nullable();
    $table->string('avatar_url')->nullable();
    $table->string('avatar_path')->nullable();
    $table->string('uploads_playlist_id', 32)->nullable();
    $table->boolean('is_enabled')->default(true)->index();
    $table->float('playback_rate')->nullable();
    $table->unsignedSmallInteger('outro_seconds')->nullable();
    $table->string('feed_etag')->nullable();
    $table->string('feed_last_modified')->nullable();
    $table->timestamp('last_refreshed_at')->nullable();
    $table->text('last_refresh_error')->nullable();
    $table->timestamps();
});

// create_videos_table
Schema::create('videos', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
    $table->string('youtube_video_id', 16)->unique();
    $table->string('title');
    $table->text('description')->nullable();
    $table->timestamp('published_at');
    $table->unsignedInteger('duration_seconds')->nullable();
    $table->unsignedInteger('resume_seconds')->nullable();
    $table->string('thumbnail_url')->nullable();
    $table->string('thumbnail_path')->nullable();
    $table->boolean('is_short')->nullable();
    $table->string('live_status', 16)->default('none');
    $table->timestamp('scheduled_start_at')->nullable();
    $table->timestamp('watched_at')->nullable();
    $table->timestamp('hidden_at')->nullable();
    $table->timestamp('unavailable_at')->nullable();
    $table->timestamp('enriched_at')->nullable();
    $table->timestamps();

    $table->index('published_at');
    $table->index(['channel_id', 'published_at']);
    $table->index(['is_short', 'live_status', 'hidden_at', 'published_at']);
    $table->index('watched_at');
    $table->index('enriched_at');
});
```

## Factories

Both models need factories with states, used throughout the test suite:

```php
ChannelFactory:  ->disabled()  ->neverRefreshed()  ->failing()
VideoFactory:    ->watched()  ->hidden()  ->short()  ->live()  ->upcoming()
                 ->unenriched()  ->unavailable()  ->archived()   // has a local thumbnail
```

`VideoFactory` defaults should produce a normal, feed-visible, unwatched video with a
plausible duration (8–25 minutes) so that most tests need no state at all.

## No seeder for real channels

A `DatabaseSeeder` that inserts real YouTube channel IDs would make `migrate:fresh --seed`
hit the network on first refresh and tie the repo to someone's taste. Seeding is factory-based
and used only by tests. Your actual channels are added through the UI.
