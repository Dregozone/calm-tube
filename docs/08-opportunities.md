# 08 — Opportunities

An investigation of where Calm Tube could fail, where it already succeeds, and which pieces of
work would add the most from here. Written for issue #48. It changes no code. Each item below
has an ID so it can be picked up as its own issue ("build O-A2").

Everything listed has been checked against the three rules in
[00-project-brief.md](00-project-brief.md#the-three-rules-that-make-this-app-what-it-is).
Ideas that broke a rule were dropped rather than listed with a warning; the few that sit close
to the line say so.

---

## 1. What the project is for

**Purpose.** Let one person keep the good part of YouTube (specific creators they chose) and
lose the part built to hold attention (homepage, sidebar, autoplay, Shorts, retitled clickbait).
It is a tool for *ending* sessions, not starting them.

**What success looks like.** These come from the goals in [01-overview.md](01-overview.md),
turned into things you could check:

| # | Success criterion | How you would notice |
| --- | --- | --- |
| S1 | youtube.com is no longer opened to find something to watch | "Open on YouTube" is rare, and used for comments or subscribing, not browsing |
| S2 | Every upload from a followed channel arrives, and nothing else does | No missed videos; no Shorts; no surprises in the feed |
| S3 | A session ends on its own | The feed reaches "all caught up"; the countdown takes you back; nothing pulls you on |
| S4 | The archive stays true and useful for years | Old titles and thumbnails intact; something watched a year ago can be found again |
| S5 | It looks after itself | It works without a queue worker, scheduler, key or model, and says when one of those is missing |
| S6 | It is more pleasant than the thing it replaces | On a phone, on a tired evening, it is easier to open than the YouTube app |

## 2. How it could fail

Grouped by cause. These drive most of the priorities in section 4.

| # | Failure | Why it is a real risk here |
| --- | --- | --- |
| F1 | **YouTube changes underneath it** | RSS has already gone dark once (Sept 2026); the Shorts probe is undocumented; `rel=0` already lost its meaning. Each change is noticed only when something looks wrong in the feed |
| F2 | **Silent failure** | No scheduler runs locally, refresh errors live on the channels page, quota exhaustion and a dead probe degrade quietly by design. "Degrade, never block" can turn into "broken for a week and nobody knew" |
| F3 | **The app becomes a guilt backlog** | Unwatched only grows. Saved for later is now built (07 warned it was "the one most likely to become another backlog"). A remaining-time figure that only climbs makes opening the app feel like a chore, and a chore is a reason to go back to YouTube |
| F4 | **Friction beats intent** | If the phone experience is a browser tab behind a login, while the YouTube app is one tap away, the moment of weakness goes to YouTube (S6) |
| F5 | **The calm erodes one feature at a time** | Every reasonable feature adds a number, a list or a choice. The brief's own warning: "settings are an invitation to relapse" |
| F6 | **The archive is lost or stops being useful** | Backups are emailed but never restored to check; nothing in the app schedules them. With thousands of videos and no search, the archive is write-only |
| F7 | **The docs mislead the people and agents building it** | Work is increasingly done by cloud workers who read `docs/` first. Several docs now contradict the code (section 5), so new work can be built to the wrong spec |

## 3. Viewpoints

Each persona is someone the app serves, or could, and what they need from it.

**The owner, at a desk, deliberately.** Opens the feed, picks something worth an hour, watches
it, leaves. Served well today. Wants: finding last month's video again (D1), notes on what was
useful (D3), a picture of where the hours went (D5).

**The owner, tired, on a phone, at 22:00.** The person the app exists for. The risk is F4: the
YouTube app is easier. Wants: an icon on the home screen that opens straight onto the feed
(C1), nothing to tap through, and a feed that is short enough to finish.

**The owner, three weeks behind.** Back from holiday to 140 unwatched videos and "41:20 left".
This is where F3 happens. Wants: permission to let things go (B1), a way to see only what is
new since they were last here, and a clear finished state.

**The owner, a year from now, as the archivist.** Wants: the archive intact (A5), searchable
(D1), and a history of what was actually watched (D2), not just what arrived.

**The owner as curator.** Has 26 channels and some have drifted: one posts reaction streams,
one stopped being interesting months ago. Wants: mute words for a channel (E1), and to be
shown channels nothing has been watched from in a long time (E2), since unfollowing is the
calmest action there is.

**The maintainer (the owner plus cloud workers).** Reads the brief and builds what it says.
Wants: docs that match the code (G1), smaller pieces of code to change safely (G2).

**Slightly wider: a friend who self-hosts it.** Explicitly a non-goal, and it should stay one.
The only things worth doing for them are the ones that also help the owner: importing
subscriptions in bulk (E3) and a channel list export (D4). Multi-user, accounts or public
hosting are not recommended (section 6).

**The creator.** Should still get the view, the watch time and a working "Open on YouTube".
Already true; nothing below changes it.

---

## 4. Opportunities

**Value**: how much it moves a success criterion or removes a failure.
**Effort**: S is about a day, M a few days, L a week or more.

### Recommended order

| Priority | ID | Item | Value | Effort | Addresses |
| --- | --- | --- | --- | --- | --- |
| **P1** | G1 | Bring the docs back in line with the code | High | S | F7 |
| **P1** | A1 | Shorts probe canary | High | S | F1, S2 |
| **P1** | A2 | "Something is wrong" line on the feed | High | S | F2, S5 |
| **P1** | C1 | Install to the home screen (web app manifest) | High | S | F4, S6 |
| **P1** | B1 | Let old unwatched videos go | High | M | F3, S3 |
| **P1** | E1 | Muted words per channel | High | S–M | S2, F5 |
| **P1** | D1 | Search your own archive | High | M | F6, S4 |
| P2 | A3 | Mark a video as a Short by hand | Med | S | F1 |
| P2 | A4 | Count API quota used today | Med | S | F2 |
| P2 | A5 | Schedule and verify the backup | Med | S | F6 |
| P2 | B2 | Cap Saved for later | Med | S | F3 |
| P2 | B3 | "New since your last visit" | Med | S–M | F3 |
| P2 | C2 | Clickable timestamps and chapters | Med | S | S6 |
| P2 | D2 | Watch history | Med | S | S4 |
| P2 | E2 | Channels you have stopped watching | Med | S–M | F5 |
| P2 | A6 | Health page | Med | M | F2, S5 |
| P3 | B4 | Batched arrivals (refresh twice a day) | Low–Med | S | S3 |
| P3 | B5 | Description summaries (local AI) | Low–Med | M | S6 |
| P3 | C3 | Speed keys on the watch page | Low | S | S6 |
| P3 | D3 | Personal notes on a video | Med | M | S4 |
| P3 | D4 | Export channels and history | Low–Med | S | F6 |
| P3 | D5 | A monthly look back | Low–Med | M | S1 |
| P3 | E3 | Import subscriptions from Google Takeout | Low–Med | M | onboarding |
| P3 | E4 | Channel groups as a feed filter | Low–Med | M | S6 |
| P3 | A7 | Make the uploads playlist the primary path | Med if RSS dies | M | F1 |
| P3 | G2 | Move the watch and feed scripts out of the Blade files | Low–Med | M | F7 |

Why this order: P1 is the smallest set that closes the biggest failure modes (silent breakage,
guilt backlog, phone friction, misleading docs) and makes the archive worth having. G1 goes
first because every later item will be built by someone who reads those docs.

---

### A. Reliability: knowing when it breaks

**A1 — Shorts probe canary.** *P1, S.* The single most likely way rule 2 breaks is the
`HEAD /shorts/{id}` probe changing its answer, and 07 says the first sign will be Shorts in the
feed. Instead: on each refresh (or once a day), probe one known Short and one known long video,
both ids in `config/calm-tube.php`. If either gives the wrong answer, log to `calm` and show a
line on the feed (A2). Two requests a day, no new dependency, and the failure is caught by the
app instead of by the eye.

**A2 — A "something is wrong" line on the feed.** *P1, S.* The feed already has one degraded
banner (no API key). Extend it to the other quiet failures, one line each, only while true:
- a channel that has failed its last N refreshes or not refreshed in N days ("Practical
  Engineering hasn't refreshed since Tuesday — see Channels");
- the Shorts canary failing (A1);
- quota exhausted today;
- a weekly pick held past its grace days because the model did not answer.

No count in the navigation, no badge: a single line where you already are, gone once fixed.

**A3 — Mark a video as a Short by hand.** *P2, S.* Already the third fallback listed in 07.
A small "This is a Short" action on the watch page sets `is_short = true` (which is a fact about
the video, not its presentation, so rule 1 allows it). Turns a leaked Short into a one-tap fix.

**A4 — Count API quota used today.** *P2, S.* `DataApiClient` knows the cost of every call.
Add it up per Pacific day in the cache, show it on the channels page and in A6, and let
`calm:enrich` stop short of the limit instead of finding it by failure.

**A5 — Schedule and verify the backup.** *P2, S.* `backup:email-db` exists but nothing in
`routes/console.php` schedules it (it may be a Forge cron; worth confirming). Then add a
`--verify` step, or a separate command, that opens the zip into a temporary SQLite file and
checks the row counts match. A backup never restored is a hope, not a backup.

**A6 — Health page.** *P2, M.* One page under settings that answers "is it working?": last
successful refresh per channel, RSS reachable or falling back, API key set and quota used (A4),
Shorts canary (A1), AI provider reachable, last backup sent, last reading-list sync. A2 is the
prompt; this is where it points. Read-only, no actions beyond the existing refresh buttons.

**A7 — Make the uploads playlist the primary path.** *P3 until needed, M.* 07 already says: if
RSS goes for good, stop pretending the no-key mode discovers anything. Worth doing the day the
feed has been 404 for a month; until then, A2 makes that visible.

### B. Calm: keeping it from becoming a backlog

**B1 — Let old unwatched videos go.** *P1, M.* The most important missing piece for the
"three weeks behind" owner. Unwatched videos older than a configurable age (say 60 days) drop
off the Unwatched tab and out of the remaining-time figure. They are not deleted, hidden or
marked watched: they stay under All and on their channel page, exactly like set-aside videos.
The feed says what it did in one line, the way sampling does ("12 older videos have been let
go — see All"). This only ever *reduces* what you see, so it sits inside rule 3. It turns a
number that only grows into one that can reach zero.

**B2 — Cap Saved for later.** *P2, S.* 07 parked a watch-later queue because it would become
a backlog; Saved is now built. A small cap (10, in config) keeps it a shortlist: at the cap,
saving says "Saved is full — watch or remove one first". No reordering, no priority.

**B3 — "New since your last visit."** *P2, S–M.* Remember when the feed was last opened and
offer a filter (or a single line, "7 new since Thursday — show only these"). Lets someone
returning from a break deal with the new and leave the rest to B1. It is a filter you choose,
not an unread badge: nothing appears in the navigation or tab title.

**B4 — Batched arrivals.** *P3, S.* Open question 1: hourly may be too frequent for the calm
goal. Try `auto_after_hours` at 12 for a few weeks. Config only; worth deciding from use.

**B5 — Description summaries.** *P3, M.* The clearest additive AI idea in 07: two sentences in
place of a sponsor-laden description, on the watch page, under the closed description. Local
model, cached once per video next to the archived description (a new column, so the archived
text itself stays untouched). Annotates; never ranks.

### C. Watching: beating the YouTube app on a phone

**C1 — Install to the home screen.** *P1, S.* Add a web app manifest (name, icons, theme
colour, `display: standalone`, `start_url: /feed`) and the matching meta tags. On a phone the
app then opens full screen from its own icon, with no browser bar and no "open in YouTube app"
handoff. No service worker needed. This is the cheapest answer to F4.

**C2 — Clickable timestamps and chapters.** *P2, S.* Parked in 07 as "genuinely useful, low
risk". Times like `04:12` in the description call `player.seekTo()`. A further step: when a
description has a chapter list, show it as a plain list under the player.

**C3 — Speed keys.** *P3, S.* `<` and `>` step through `playback_rates` for the channel,
matching the existing select. Small, and it saves reaching for the menu.

### D. The archive: making it worth keeping

**D1 — Search your own archive.** *P1, M.* "That video about bridge foundations." Search the
archived titles and descriptions of videos from channels you follow (and have followed), from
a box on the feed or its own page, results in `published_at DESC`. No search of YouTube, so
"the app cannot discover a channel you haven't chosen" still holds. `LIKE` across title and
description is fine at this size and works on both SQLite and MySQL. 07 lists natural-language
search as "genuinely in the spirit of the tool"; plain search comes first.

**D2 — Watch history.** *P2, S.* A page listing what you watched, newest first, by
`watched_at`, paginated like the feed. Reflective and finite. Also the place to un-watch
something marked by mistake.

**D3 — Personal notes on a video.** *P3, M.* A short note (optionally at a timestamp) on the
watch page, shown on the card as a small marker and included in search (D1). Turns the archive
from "what I saw" into "what I took from it".

**D4 — Export channels and history.** *P3, S.* `calm:export` writing channels, and watched
videos with dates, to JSON or CSV. Your data in a form that outlives the app.

**D5 — A monthly look back.** *P3, M, close to the line.* "In November: 14 h across 9
channels; most from Practical Engineering." Retrospective only, on its own page, never on the
feed. No streaks, goals or comparisons, which would turn it into a game.

### E. Curation: following fewer, better

**E1 — Muted words per channel.** *P1, S–M.* Some channels mix what you came for with things
you never want: "reacts", "LIVE", "podcast clip", "#shorts" in a title that dodged the probe.
A short list of words on the channel editor; a matching video is set aside exactly like
sampling (`sampled_out_at` or a sibling column), stays on the channel page with its own tab,
and the feed says how many. Reduces only, uses the title archived at first ingest, needs no
model.

**E2 — Channels you have stopped watching.** *P2, S–M.* On the channels page, a quiet section:
"Nothing watched from these in 90 days" with Disable beside each. The app suggesting you follow
*less* is the one suggestion that fits rule 3. Never shown on the feed.

**E3 — Import subscriptions from Google Takeout.** *P3, M.* Upload `subscriptions.csv`, tick
the channels you want, add them. Useful once for the owner after a reset and for anyone else
trying the app. Each channel goes through the existing add path, one by one.

**E4 — Channel groups as a feed filter.** *P3, M.* Name a few groups ("Learning", "Unwind") and
filter the feed by one, the same way the channel filter works. Only worth it past ~40 channels.

### G. Maintainability

**G1 — Bring the docs back in line with the code.** *P1, S.* See section 5. Cloud workers read
the brief first, so every contradiction is a chance to build the wrong thing.

**G2 — Move the watch and feed scripts out of the Blade files.** *P3, M.* `⚡watch.blade.php`
is ~1,100 lines, much of it player JavaScript (resume, outro, mask, countdown). Moving that into
`resources/js` modules would let it be unit tested with Vitest (already installed) instead of
only through browser tests. Do it when the next change to the watch page is due, not as its
own project.

---

## 5. Docs that disagree with the code (input for G1)

| Where | Says | Reality |
| --- | --- | --- |
| [00-project-brief.md](00-project-brief.md#status) | "Design complete. A full failing test suite exists… start at Phase 0" | The app is built and in daily use; phases 0–10 are done and many features since |
| `CLAUDE.md` (generated) | "runs under Herd, never deployed" | Deployed to Forge (the brief itself says so) |
| [01-overview.md](01-overview.md#non-goals) | "Ordering is `published_at DESC`. Nothing else." | Oldest, longest and shortest sorts exist (the brief's rule 3 was updated; the overview wasn't) |
| [04-routes-and-ui.md](04-routes-and-ui.md#screen-1--feed-feed) | 24 per page | `feed.per_page` is 18 |
| [07-open-questions.md](07-open-questions.md#questions-worth-answering-after-some-real-use) | Q2: "Currently it defaults to all" | Defaults to unwatched (settled in the same file) |
| [07-open-questions.md](07-open-questions.md#a-watch-later-queue) | Watch-later queue "left out on purpose" | Saved for later shipped (#43) |
| [07-open-questions.md](07-open-questions.md#marking-watched-at-90) | Marking watched near the end deferred | Partly answered: per-channel "Finish early" (outro) and 95% for reading-list videos |
| [07-open-questions.md](07-open-questions.md#explicitly-settled-for-the-record) | "Database: SQLite"; "Feed layout … 24 per page" | SQLite locally, MySQL in production; 18 per page |

## 6. Considered and not recommended

| Idea | Why not |
| --- | --- |
| Multi-user accounts, public hosting | A non-goal; it would bring sign-up, abuse, and quota sharing for no gain to the owner |
| "Worth my time?" scores, smart ordering, "best of the week" across channels | Rule 3. The weekly pick is the deliberate exception, and only within one channel |
| Streaks, goals, watch-time targets | Gamification is the pull this app removes |
| Background or lock-screen audio for music mixes | The API terms forbid a hidden player; the music page is correct as it is |
| Notifications of new uploads | Non-goal; a notification is the app reaching out to start a session |
| Comments or likes inside the app | Non-goal; "Open on YouTube" is the right pressure valve |
| Transcript summaries | Needs caption access and a careful ToS reading (07); B5 gets most of the value without it |
| Legacy `/c/` URL resolution | Pasting a video link already covers it with an official endpoint |

## 7. Issues

Each issue is one pull request, and they can merge in any order.

| Issue | Items | Priority |
| --- | --- | --- |
| #50 | G1 — Docs match the code (section 5) | P1 |
| #51 | A1 + A2 — Shorts canary, and the feed's "something is wrong" line | P1 |
| #52 | C1 — Web app manifest and icons | P1 |
| #53 | B1 — Let old unwatched videos go | P1 |
| #54 | E1 — Muted words per channel | P1 |
| #55 | D1 — Search the archive | P1 |
| #56 | A3 — Mark a video as a Short by hand | P2 |
| #57 | A4 + A6 — Quota count and health page | P2 |
| #58 | A5 + D4 — Schedule and verify the backup; export | P2 |
| #59 | B2 + B3 — Cap Saved; new since your last visit | P2 |
| #60 | C2 + C3 — Timestamps, chapters, speed keys | P2 |
| #61 | D2 + D5 — Watch history and monthly look back | P2 / P3 |
| #62 | E2 + E4 — Dormant channels and channel groups | P2 / P3 |
| #63 | E3 — Import from Google Takeout | P3 |
| #64 | D3 — Personal notes on a video | P3 |
| #65 | B5 — Description summaries | P3 |

Not filed: **B4** (refresh twice a day) is a config decision to make from use, not a build;
**A7** waits until RSS has been gone for good; **G2** is offered as optional inside #60.
