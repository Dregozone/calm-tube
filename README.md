# Calm Tube

A personal app for following a hand-picked set of YouTube channels without ever visiting
youtube.com's homepage, recommendations or sidebar.

One reverse-chronological list of what the channels you chose have published. No algorithm,
no autoplay, no "up next", no Shorts. Single user: developed locally under Herd, and deployed
on Laravel Forge at [calm-tube.on-forge.com](https://calm-tube.on-forge.com).

Three rules the app is built around, and none of them bend:

1. **Archived metadata is immutable.** A title or thumbnail changed on YouTube after you first
   saw the video never changes here.
2. **Shorts never appear.** Not filtered by default — excluded, with no toggle to show them.
3. **Nothing suggests another video.** The one exception is a single explicit "next unwatched
   from this channel" button at the end of a video, which you click or you don't.

The full design lives in [docs/](docs/), starting with
[the project brief](docs/00-project-brief.md).

---

## Running it

```bash
composer run dev
```

That is `php artisan dev`, which runs the server and Vite together. Under Herd the app is
already served at `http://calm-tube.test`, so `npm run dev` on its own is usually enough.

**Nothing needs to be running in the background.** There is no queue worker and no cron to
remember:

- Refreshes are **synchronous**. `RefreshChannel` is not a `ShouldQueue`, so the `jobs` table is
  never written to and there is nothing to drain.
- Opening a feed that has not been refreshed for **6 hours refreshes it by itself**, after the
  page has rendered. What it finds is announced — *"12 new videos arrived while you were away"* —
  rather than slid into the grid you are reading.
- The **Refresh all** button always works, and holds nothing back.

The only thing you lose without a scheduler is refreshing while the app is closed, and the
nightly housekeeping. On Forge the scheduler runs them. Locally, if you want them, run it in a
second terminal:

```bash
php artisan schedule:work
```

`CALM_TUBE_AUTO_REFRESH_HOURS=0` turns the automatic refresh off.

---

## Setup

```bash
composer setup
```

That installs both sets of dependencies, writes `.env`, generates a key, migrates and builds.

Register an account at `/register`, then add channels at `/channels`. Registration stays open
so the account can be recreated after a `migrate:fresh`.

### The YouTube API key

Add one to `.env`:

```
YOUTUBE_API_KEY=
```

The app boots and runs without it, but a lot is unavailable:

| Without a key | With a key |
| --- | --- |
| Durations are blank | Durations, live status and Shorts detection work |
| A pasted `@handle` can't be resolved — only a raw `UC…` channel ID | Any handle, URL or video link resolves |
| **Discovery fails entirely while YouTube's RSS feed is down** | Refreshes fall back to the uploads playlist |

That last row matters right now: YouTube's `/feeds/videos.xml` has been answering 404
intermittently since late 2025, so refreshes are currently running on the uploads playlist,
which costs one quota unit per channel. Roughly 600 units a day at hourly refreshes, against
a 10,000 unit allowance.

### Personal Assistant

The **Videos** and **Courses** pages read Personal Assistant's reading list. Add its address and the
identifier and token its reading list API checks:

```
READING_LIST_URL=https://personal-assistant.example
READING_LIST_IDENTIFIER=
READING_LIST_TOKEN=
```

Set the same identifier and token in Personal Assistant's own `.env`
(`READING_LIST_API_IDENTIFIER`, `READING_LIST_API_TOKEN`). Without them the rest of the app is
unaffected, and the Videos page says what is missing.

---

## Commands

| Command | What it does |
| --- | --- |
| `php artisan calm:refresh` | Fetch new uploads from every enabled channel |
| `php artisan calm:backfill` | Recover older uploads the RSS window can no longer reach |
| `php artisan calm:enrich` | Fill in durations and live status for videos still missing them |
| `php artisan calm:archive` | Download thumbnails and avatars not yet stored locally (`--repair` also re-downloads any whose stored copy is missing) |
| `php artisan calm:sample` | Re-apply channel sample limits across their whole history |
| `php artisan calm:prune-runs` | Trim refresh history older than 30 days |
| `php artisan calm:summarize` | Write AI summaries of descriptions on channels switched on for them (`--limit=20`, newest first) |
| `php artisan calm:reading-list` | Fetch the YouTube videos and courses on Personal Assistant's reading list |
| `php artisan backup:email-db` | Dump and zip the database, and email the zip; `--verify` reads it back first (see [Backups](#backups)) |
| `php artisan calm:export {path?}` | Write channels and watch history to a JSON file (see [Exporting](#exporting)) |

`calm:prune-runs` is the only thing in the app that deletes on a schedule, and it only touches
operational history. Videos and channels are kept forever.

Scheduled: refresh hourly, enrich at 04:00, archive at 04:30, prune Mondays at 05:00, reading
list at 05:30, and the verified backup Sundays at 03:20 (only when a recipient is set).

---

## Keyboard

| Key | Does |
| --- | --- |
| `g` then `f` | Feed |
| `g` then `c` | Channels |
| `/` | Focus this page's one text control — the channel filter, or the add form |
| `?` | Show every shortcut that works on this page |
| `Esc` | Close a modal, or stop the end-of-video countdown |

On the watch page, for the player:

| Key | Does |
| --- | --- |
| `Space` or `k` | Play / pause (or resume, when a "you stopped at" prompt is showing) |
| `←` / `→` | Back / forward 10 seconds (`seek_seconds` in `config/calm-tube.php`) |
| `f` | Fullscreen |
| `m` | Mute |

These work however you last touched the video: clicking the player would normally hand it the
keyboard, so the page takes the focus straight back.

There is deliberately no `j`/`k` card-by-card navigation. That is a scrolling-speed feature,
and speed is not the goal.

---

## Music

Long mixes to put on in the background: **Music** in the sidebar. Paste a YouTube link and it
joins the list below the form; press play on a card and it plays right there, in place of its
thumbnail, without leaving the page.

- Play/pause, start again, and a progress bar you can click to jump.
- Only one mix plays at a time, and a mix that ends starts again.
- Each mix remembers where you stopped. Leaving the page stops the music and keeps your place,
  so open it in its own tab to keep it going while you browse.
- `Space` plays or pauses the last mix you played.

Mixes are kept apart from your channels and never appear in the feed. Adding one needs no API
key.

---

## Videos from your reading list

**Videos** in the sidebar shows the YouTube videos on Personal Assistant's reading list, in its
order: the item's own title, the video's thumbnail and length, its category and how far through
it the list says you are. Clicking one plays it here, in the usual player.

- Only real video links count: `youtube.com/watch`, `youtu.be` and `/live`. Shorts never do,
  and anything at 90% or more is done and left off.
- The list is kept here, so the page works when Personal Assistant doesn't answer, with
  "Last updated …" beside a **Refresh** button. It refreshes itself once a day on the
  scheduler, and when you open the page and it is more than a day old.
- A video from a channel you don't follow is archived like any other (that takes the API key),
  but the channel never joins your feed or your channels list. Add it on the Channels page if
  you want to follow it after all.

When a reading list video ends (or passes 95%), there is no countdown back to your list. Instead:
*"Nice one, that's one off the list!"*, with **Mark as watched**, which sets the item to 90% in
Personal Assistant. Finishing it off there stays Personal Assistant's job; at 90% it is plain
to see when you scroll the list. If Personal Assistant can't be reached it says so and the
video stays on the page. Every other video ends exactly as before.

## Courses from your reading list

**Courses** in the sidebar shows every reading list item in the `Course` category (any case,
spaces ignored): its title, how long it takes, a progress bar, your notes and an **Open
course** link that opens it in a new tab. Courses you have started come first, then the rest
by Personal Assistant's priority (important × urgent); anything at 90% or more waits in a
collapsed **Finished** group. It shares the Videos page's copy of the list, so the same fetch,
daily refresh and **Refresh** button keep both up to date.

---

## Working through a backlog

The feed opens on **Unwatched**, and remembers whichever you last chose after that.

Two bulk actions, because clearing fifty videos one at a time is not a feature:

- **Mark page watched** on the feed — clears the twenty-four in front of you.
- **Mark all as watched** on a channel page — clears that channel entirely.

Both offer **Undo**, and neither deletes or hides anything. The videos stay in your archive,
still reachable from the channel page; they just stop waiting for you.

### Channels that publish too much

Some channels post one real video a day and a dozen clips cut out of it. On the channel's
**Edit** screen, *"How much of this channel reaches your feed"* keeps only the longest few of
each day; everything else stays on the channel page under a **Set aside** tab.

Length is the whole rule, which is why it is per channel and off by default — it works on a
clip farm and is worthless on a channel whose uploads are all a similar length.

### Channels that end every video with an ad

Some channels close every upload with the same sponsor plug. Set how long it runs with the
**Finish early** picker on the watch page, or *"Finish early (seconds)"* on the channel's
**Edit** screen, and each of its videos counts as finished that many seconds before the end: it is marked watched and the countdown back to your list starts, while the plug plays
on underneath in case you want it. Press *Stay here* to watch to the end.

Feed thumbnails show how long a video will take **you**: the channel's outro is left off and its
speed applied, so a 10:00 video on a 2× channel shows `5:00 · 2×`. The watch page always shows
the real length.

Long videos remember where you stopped. Reopening one offers "Resume from 18:42" rather than
seeking there on its own, and the card shows a thin bar across the thumbnail.

---

## Backups

The database (the archive, watched history and mixes) is backed up by the app's own
scheduler, weekly on Sundays at 03:20, running

```bash
php artisan backup:email-db --verify
```

It dumps the database with [spatie/laravel-backup](https://spatie.be/docs/laravel-backup),
zips it, and emails the zip through Resend. On Forge that needs the scheduler running (Forge's
"Laravel scheduler" cron, `php artisan schedule:run` every minute), not a separate scheduled
job for the backup: one of each would send two. Without `BACKUP_RECIPIENT_EMAIL` the scheduled
backup is skipped, so an app with no backup configured runs as before. On Forge, set:

```
MAIL_MAILER=resend
RESEND_API_KEY=
MAIL_FROM_ADDRESS=
BACKUP_RECIPIENT_EMAIL=
```

`BACKUP_ARCHIVE_PASSWORD` encrypts the zip, if set.

- **No recipient** — the command fails straight away with *"No backup recipient is configured"*,
  before dumping anything.
- **Too big for Resend** — Resend refuses an email over 40 MB, counting the attachment after
  base64 encoding. A bigger backup is not attached: the email still goes, says it was too big
  and where the zip is on the server, and its subject ends *"(too big to attach)"*. The
  limit is `BACKUP_ATTACHMENT_LIMIT_BYTES`.
- **Verification failed** — with `--verify`, the new zip is read back before the email goes
  (`App\Services\BackupVerifier`). A SQLite dump is restored into a throwaway SQLite file; a
  MySQL dump is read back by counting the rows of its `INSERT` statements. The row counts of
  `channels`, `videos` and `mixes` (`backup.mail.verify_tables`) are compared with the live
  database. On a mismatch, or a zip that can't be read, the email still goes, says so at the
  top, and its subject ends *"(verification failed)"*; the command exits non-zero and logs to
  the `calm` channel. A refresh that lands between the dump and the check can cause a false
  alarm, which is why it runs in the small hours.

**What's in it.** Channels, videos (watched, skipped, hidden, resume points), mixes, digests,
the reading list and your login. Left out, in `backup.mail.excluded_tables`: `archived_images`,
which is nearly all of the database, plus sessions, cache, jobs and `refresh_runs`. That takes
the zip from about 40 MB to well under 1 MB.

**Restoring.** On a fresh database:

```bash
php artisan migrate                # creates every table, including the left-out ones
mysql <database> < <dump>.sql      # the dump drops and recreates each table it holds
php artisan calm:archive --repair  # downloads the thumbnails and avatars again
```

Until the repair runs, each card shows YouTube's current thumbnail. The images downloaded again
are what YouTube serves today, so a thumbnail an uploader has changed since won't match the
original.

The zip stays in `storage/app/<APP_NAME>/` until the next deploy. Tests run the real backup
against a throwaway SQLite file, so they need the `sqlite3` binary.

### Exporting

```bash
php artisan calm:export                     # storage/app/exports/calm-tube-<date>.json
php artisan calm:export ~/calm-tube.json
```

Not a backup, but something another tool can read: every channel (YouTube id, title, custom
name, handle, enabled, followed, and its settings: group, speed, outro, sampling, muted words,
snooze) and every watched video (YouTube id, archived title, channel, published, watched at,
length). No images, so the file stays small.

---

## Development

```bash
php artisan test --compact
composer quality
```

`composer quality` runs Rector, Pint and PHPStan at level 7. Both should be clean before a
commit.

The test suite blocks the network (`Http::preventStrayRequests()`), so a forgotten fake fails
loudly instead of reaching YouTube or Personal Assistant. Fixtures live in
`tests/Fixtures/youtube/`, with one fake helper per endpoint.

`tests/Browser` drives the watch page in a real browser through Pest's browser plugin, with a
stand-in for YouTube's player. It needs Playwright's Chromium once:

```bash
npx playwright install chromium
```
