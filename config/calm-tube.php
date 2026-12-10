<?php

declare(strict_types=1);

// Production has no Ollama; an OpenRouter key there is enough to switch over.
$aiProvider = env('CALM_TUBE_AI_PROVIDER') ?? (filled(env('OPENROUTER_API_KEY')) ? 'openrouter' : 'ollama');

return [

    /*
    |--------------------------------------------------------------------------
    | YouTube Data API Key
    |--------------------------------------------------------------------------
    |
    | Used only to enrich videos discovered through each channel's public RSS
    | feed, and to resolve a pasted handle to a channel. The app must boot and
    | run without it: durations are simply unavailable until one is set.
    |
    */

    'api_key' => env('YOUTUBE_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Refresh
    |--------------------------------------------------------------------------
    |
    | Applied to every outbound request. Refreshes run synchronously, so these
    | values are also how long a manual refresh can make you wait.
    |
    */

    'refresh' => [
        // YouTube's RSS feed is free and unmetered, but it has been answering
        // 404 intermittently since late 2025, so a refresh falls back to the
        // uploads playlist when it does. Turn this off to skip the feed
        // entirely if it stays down, at one quota unit per channel per refresh.
        'try_feed' => env('CALM_TUBE_TRY_FEED', true),
        'timeout' => 10,
        'retries' => 2,
        'retry_delay' => 1000,

        // A web request gets 30 seconds from PHP, which a run over every
        // channel can outlast. Each channel restarts the clock with this
        // long, so a big haul of Shorts to probe cannot cut a run short.
        // The command line has no limit and is left without one.
        'seconds_per_channel' => 120,

        // Refresh history is operational log data, not part of the archive,
        // and it is the only thing this app ever deletes on a schedule.
        'keep_runs_for_days' => 30,

        // Opening a feed nobody has refreshed for this long refreshes it,
        // after the page has rendered, so the app stays current without a
        // scheduler running in the background. 0 turns it off.
        'auto_after_hours' => env('CALM_TUBE_AUTO_REFRESH_HOURS', 2),

        // That refresh goes a few channels per request, starting no new one
        // after this long, and the page asks for the next few. Every channel
        // in one request took longer than the 60 seconds nginx waits, and
        // the page behind the proxy answered with a 504.
        'auto_batch_seconds' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Quota
    |--------------------------------------------------------------------------
    |
    | YouTube gives a key 10,000 units a day, reset at midnight Pacific time.
    | Every call this app makes costs one, and each is counted, so the health
    | page can say how much is left and calm:enrich can stop short of the
    | limit instead of finding it by failing. enrich_headroom is what enrich
    | leaves for the refreshes that matter more.
    |
    */

    'quota' => [
        'daily_limit' => 10000,
        'enrich_headroom' => 2000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Availability
    |--------------------------------------------------------------------------
    |
    | A video can disappear, or stop being playable here, after it arrives.
    | calm:enrich looks again at unwatched videos from the last recheck_days,
    | each at most once every recheck_after_hours, at one quota unit per 50:
    | gone ones leave the feed, and "Can't play here" is set or cleared.
    | region is the two-letter country you watch from, used to spot a video
    | blocked there; left null, region blocks are not looked for.
    |
    */

    'availability' => [
        'region' => null,
        'recheck_days' => 90,
        'recheck_after_hours' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Health
    |--------------------------------------------------------------------------
    |
    | The settings health page calls an enabled channel stale when it has not
    | refreshed successfully for this long.
    |
    */

    'health' => [
        'stale_after_hours' => 24,

        // The feed names an enabled channel whose last this-many refreshes
        // all failed, or which has not refreshed successfully for this many
        // days, until either stops being true.
        'failed_refreshes' => 3,
        'channel_stale_days' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Shorts Detection
    |--------------------------------------------------------------------------
    |
    | Neither the RSS feed nor the Data API says whether a video is a Short, so
    | detection is a duration gate plus a probe of youtube.com/shorts/{id}.
    | Anything longer than probe_max_seconds cannot be a Short and is never
    | probed. When the probe cannot answer, fallback_max_seconds decides, which
    | deliberately keeps genuinely short videos of 1 to 3 minutes.
    |
    */

    'shorts' => [
        'probe' => true,
        'probe_max_seconds' => 180,
        'fallback_max_seconds' => 60,

        // The probe is undocumented, so it is checked against two videos
        // whose answer is known, at most once a day, on a refresh: one Short
        // and one long-form video. A wrong answer puts a line on the feed
        // until a check passes again; a probe that cannot answer says nothing.
        // Left null, each is taken from your own archive: the newest Short
        // longer than fallback_max_seconds (which only the probe can have
        // called a Short) and the newest video longer than probe_max_seconds.
        'canary' => [
            'enabled' => true,
            'short_video_id' => null,
            'long_video_id' => null,
            'every_hours' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Archived Images
    |--------------------------------------------------------------------------
    |
    | Thumbnails are downloaded once and served from the app, so that a
    | thumbnail swapped on YouTube later cannot change what you see. The
    | `images` disk keeps them in the database: the production host wipes its
    | filesystem on every deploy, and an archive that can vanish is not one.
    |
    | The URL is whatever YouTube returned. Google's documentation asks
    | applications to use thumbnail URLs exactly as given rather than
    | substituting domains or guessing at variants, and the real feeds bear
    | that out: they return sharded hosts like i1.ytimg.com that no pattern
    | would have predicted. Cropping to 16:9 is the UI's job.
    |
    */

    'images' => [
        'disk' => 'images',
        'path' => 'calm-tube',
        'minimum_bytes' => 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Player
    |--------------------------------------------------------------------------
    |
    | Playback speed is remembered per channel, because it is a property of the
    | speaker rather than of any one video. The rates below are the ones the
    | YouTube IFrame API accepts for every video; anything else is refused
    | rather than silently ignored by the player.
    |
    | countdown_seconds is how long the end-of-video modal waits before
    | returning you to your list. Leaving is automatic; arriving anywhere new
    | never is.
    |
    */

    'player' => [
        'playback_rates' => [1.0, 1.25, 1.5, 1.75, 2.0],
        'countdown_seconds' => 3,

        // You clicked the video, so it plays. This is not the autoplay the
        // app exists to avoid: that one picks the next video for you, and
        // nothing here ever will. A part-watched video never autoplays,
        // because it has a question to ask you first.
        'autoplay' => env('CALM_TUBE_AUTOPLAY', true),

        // YouTube draws clickable end cards over the last seconds of a video,
        // inside the iframe where no embed parameter can remove them. For that
        // stretch a transparent layer covers the picture and swallows the
        // clicks; the control bar stays exposed, and clicking the layer
        // pauses, which is what clicking a video is for. Set to 0 to allow
        // end cards through.
        'end_card_mask_seconds' => 20,

        // How far the left and right arrow keys jump on the watch page.
        'seek_seconds' => 10,

        // Where the player API script is loaded from. Only ever changed by
        // the browser tests, which stand in a player they can end on cue.
        'iframe_api_url' => 'https://www.youtube.com/iframe_api',
    ],

    /*
    |--------------------------------------------------------------------------
    | AI
    |--------------------------------------------------------------------------
    |
    | Locally, a model through Ollama, so nothing leaves the machine and there
    | is no key to keep. Where Ollama cannot run, setting OPENROUTER_API_KEY
    | switches to a small hosted model instead; that sends the week's titles,
    | descriptions, your channel note and your history with the channel to
    | OpenRouter. Like every other dependency it is optional: when neither
    | answers, whatever asked simply waits or falls back.
    |
    | A non-thinking model on purpose: this is a small choice, and reasoning
    | models bill for deliberating over it.
    |
    */

    'ai' => [
        'provider' => $aiProvider,
        'model' => env('CALM_TUBE_AI_MODEL', $aiProvider === 'openrouter' ? 'google/gemini-2.5-flash-lite' : 'qwen3.5:4b'),

        // A local model on a laptop is slow, and this runs inside a refresh.
        'timeout' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Description Summaries
    |--------------------------------------------------------------------------
    |
    | Two plain sentences on what a video covers, above its closed description
    | on the watch page. Only on channels you switch it on for in the channel's
    | settings, since in production each one is a paid call, and only once per
    | video. Asked for after the page has rendered, so a slow or absent model
    | never holds the page up.
    |
    */

    'summaries' => [
        // Shorter than this says too little to condense.
        'min_chars' => 200,

        // How much of the description the model is shown.
        'description_chars' => 4000,

        // The longest summary kept, in characters.
        'max_chars' => 400,

        // A web request gets 30 seconds from PHP.
        'timeout' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Weekly Picks
    |--------------------------------------------------------------------------
    |
    | A channel sampled by the week holds its uploads until the week closes
    | (Monday to Sunday), then keeps the best few. The week closes at
    | closes_at_hour on Monday (app timezone), kept clear of midnight when the
    | server is busiest, and the first refresh after that asks the model. If
    | it cannot answer, the week stays held and the next refresh asks again,
    | until grace_days have passed, when the longest uploads are kept instead. Only the most recently closed week is
    | ever put to the model; anything older is settled by length.
    |
    */

    'weekly' => [
        'closes_at_hour' => 2,

        'grace_days' => 2,

        // How much of your history with the channel the model is shown.
        'history' => 15,

        // Descriptions are trimmed to this before they reach the model.
        'description_chars' => 400,
    ],

    /*
    |--------------------------------------------------------------------------
    | Feed
    |--------------------------------------------------------------------------
    |
    | Small enough that a page feels finite, large enough not to paginate
    | constantly. There is no infinite scroll.
    |
    */

    'feed' => [
        'per_page' => 18,

        // A fresh session opens on what you have not seen rather than on the
        // whole archive. Whichever you last chose is remembered after that.
        'default_filter' => 'unwatched',

        // Snoozing a channel keeps what is already here and lets nothing it
        // publishes over this many days into the feed, ever.
        'snooze_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Channels
    |--------------------------------------------------------------------------
    |
    | The channels page lists channels that published in this many days and
    | that you watched nothing from, with Disable beside each. Following fewer
    | is the one suggestion this app makes, and only there.
    |
    */

    'channels' => [
        'dormant_after_days' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reading List
    |--------------------------------------------------------------------------
    |
    | The videos page shows the YouTube videos on Personal Assistant's reading
    | list (services.reading_list holds where it is). Its answer is kept here,
    | so the page still works when Personal Assistant does not.
    |
    | Personal Assistant alone completes an item. Finishing one here moves it
    | to done_percent, which is plainly finished when you scroll the list there
    | and is also the point past which the videos page stops showing it.
    |
    */

    'reading_list' => [
        // Refreshed by the scheduler once a day, and by opening the videos
        // page when the copy is older than this.
        'refresh_after_hours' => 24,

        'done_percent' => 90,

        // A reading list video counts as finished this far in, as well as at
        // the end or its channel's outro, because the last few percent are
        // usually credits.
        'finished_at_percent' => 95,
    ],

    /*
    |--------------------------------------------------------------------------
    | One-time import
    |--------------------------------------------------------------------------
    |
    | Moving the library to production is a push: `calm:push` on the machine
    | that has it, into an endpoint on the server that exists only while this
    | token is set. Unset (the normal state) the endpoint answers 404, and once
    | an import finishes it stays closed even if the token is left behind.
    |
    */

    'import' => [
        'token' => env('CALM_IMPORT_TOKEN'),

        // Anything shorter is treated as unset rather than trusted.
        'minimum_token_length' => 32,
    ],

    /*
    |--------------------------------------------------------------------------
    | Embedding
    |--------------------------------------------------------------------------
    |
    | Sites allowed to show Calm Tube in a frame, besides Calm Tube itself:
    | origins separated by spaces, e.g. the Life OS game on
    | "http://localhost:5173 http://localhost:4173". Framed, you log in once
    | and stay logged in there, on a session kept apart from your normal one
    | (see EmbeddedSession). Unset, nothing else may frame it.
    |
    */

    'embed' => [
        'origins' => array_values(array_filter(explode(' ', (string) env('CALM_TUBE_EMBED_ORIGINS', '')))),
    ],

];
