<?php

use App\Exceptions\ReadingListException;
use App\Models\ReadingListItem;
use App\Models\Video;
use App\Services\DescriptionSummaries;
use App\Services\ReadingList\ReadingListSync;
use App\Support\DescriptionRenderer;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    public Video $video;

    /** Where the video was opened from: "videos", or empty for the feed. */
    #[Url]
    public string $from = '';

    /** The channel's playback speed as a form value; empty means normal. */
    public string $playbackRate = '';

    /** The channel's outro length as a form value; empty means none. */
    public string $outroSeconds = '';

    public function mount(): void
    {
        $this->playbackRate = $this->video->channel->playback_rate === null
            ? ''
            : (string) $this->video->channel->playback_rate;

        $this->outroSeconds = $this->video->channel->outro_seconds === null
            ? ''
            : (string) $this->video->channel->outro_seconds;
    }

    /**
     * Named after the video, so a tab or a history entry says which one. The
     * layout is flush because every pixel of height is the player's.
     */
    public function render(): View
    {
        return $this->view()
            ->title($this->video->title)
            ->layout('layouts::app', ['flush' => true]);
    }

    /**
     * Where the video counts as over: its channel's outro plug left off, or
     * zero for the real end. An outro as long as the video itself is a
     * mistake in the setting, not a video to skip entirely.
     */
    public function outroSeconds(): int
    {
        $outro = $this->video->channel->outro_seconds ?? 0;

        if ($this->video->duration_seconds !== null && $outro >= $this->video->duration_seconds) {
            return 0;
        }

        return $outro;
    }

    public function markWatched(): void
    {
        if ($this->video->isWatched()) {
            return;
        }

        // Finished, so there is nothing left to resume, and nothing left to
        // save for later either.
        $this->video->forceFill([
            'watched_at' => now(),
            'resume_seconds' => null,
            'saved_for_later_at' => null,
        ])->save();
    }

    /**
     * Moves the video off the main feed onto its Saved tab, or back again.
     * Only somewhere to put a video for another time: watching it, or hiding
     * it, takes it off the Saved tab just the same.
     */
    public function toggleSavedForLater(): void
    {
        $this->video->forceFill([
            'saved_for_later_at' => $this->video->isSavedForLater() ? null : now(),
        ])->save();
    }

    public function markUnwatched(): void
    {
        $this->video->forceFill(['watched_at' => null, 'resume_seconds' => null])->save();
    }

    /**
     * The embedded player forgets where you were between visits, so the
     * position is written here every few seconds while it plays.
     *
     * Renders nothing: the page is already showing the video, and a re-render
     * every few seconds for a number nothing on screen reads would be waste.
     */
    public function saveProgress(int $seconds): void
    {
        $this->skipRender();

        if ($seconds < 0) {
            return;
        }

        $this->video->forceFill(['resume_seconds' => $seconds])->save();
    }

    /**
     * Back to the beginning, and stay there.
     */
    public function clearProgress(): void
    {
        $this->video->forceFill(['resume_seconds' => null])->save();
    }

    public function toggleWatched(): void
    {
        $this->video->isWatched()
            ? $this->markUnwatched()
            : $this->markWatched();
    }

    /**
     * Whether to ask the model for a summary once the page has rendered.
     */
    public function wantsSummary(): bool
    {
        return app(DescriptionSummaries::class)->wants($this->video);
    }

    /**
     * Called by wire:init, after the page is on screen, so a slow or absent
     * model never holds the page up. Failing leaves the page as it was.
     */
    public function summarize(DescriptionSummaries $summaries): void
    {
        $summaries->summarize($this->video);
    }

    /**
     * The player reports a video YouTube no longer has, which is the earliest
     * signal available; the nightly sweep would otherwise find it eventually.
     */
    public function markUnavailable(): void
    {
        $this->video->forceFill(['unavailable_at' => now()])->save();
    }

    /**
     * The player refused to show the video here (embedding off, or a
     * restriction it cannot get past), which marks its card "Can't play here".
     */
    public function markNotEmbeddable(): void
    {
        if (! $this->video->isNotEmbeddable()) {
            $this->video->forceFill(['not_embeddable_at' => now()])->save();
        }
    }

    /**
     * It played after all, so whatever stopped it before no longer does.
     */
    public function markEmbeddable(): void
    {
        $this->video->forceFill(['not_embeddable_at' => null])->save();
    }

    /**
     * Speed belongs to the speaker, not to one video, so it is stored on the
     * channel and applied to everything it publishes from here on.
     */
    public function updatedPlaybackRate(): void
    {
        /** @var list<float> $allowed */
        $allowed = config('calm-tube.player.playback_rates');

        $this->validateOnly('playbackRate', [
            'playbackRate' => [
                'nullable',
                Rule::in(array_map(fn (float $rate): string => (string) $rate, $allowed)),
            ],
        ]);

        $this->video->channel->forceFill([
            'playback_rate' => $this->playbackRate === '' ? null : (float) $this->playbackRate,
        ])->save();

        $this->dispatch('playback-rate-changed', rate: $this->video->channel->effective_playback_rate);
    }

    /**
     * The < and > keys: one step down or up the rates the player accepts,
     * stopping at either end, saved exactly as choosing from the select is.
     */
    public function stepPlaybackRate(int $direction): void
    {
        /** @var list<float> $rates */
        $rates = array_values(config('calm-tube.player.playback_rates'));
        $current = $this->video->channel->effective_playback_rate;

        $index = collect($rates)->search(fn (float $rate): bool => abs($rate - $current) < 0.001);
        $index = $index === false ? array_search(1.0, $rates, true) : $index;
        $next = $rates[max(0, min(count($rates) - 1, (int) $index + ($direction <=> 0)))];

        $this->playbackRate = $next === 1.0 ? '' : (string) $next;

        $this->updatedPlaybackRate();
    }

    /**
     * Set here because the plug playing in front of you is when you notice
     * it. Like speed, it belongs to the channel, and it applies to the video
     * you are watching straight away.
     */
    public function updatedOutroSeconds(): void
    {
        $this->validateOnly('outroSeconds', [
            'outroSeconds' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        $this->video->channel->forceFill([
            'outro_seconds' => $this->outroSeconds === '' ? null : (int) $this->outroSeconds,
        ])->save();

        $this->dispatch('outro-changed', seconds: $this->outroSeconds());
    }

    /**
     * The lengths offered in the picker, plus whatever odd number was typed
     * into the channel's edit screen, so the picker never misreports it.
     *
     * @return list<int>
     */
    public function outroChoices(): array
    {
        $choices = [5, 10, 15, 20, 25, 30, 45, 60];
        $current = $this->video->channel->outro_seconds;

        if ($current !== null && ! in_array($current, $choices, true)) {
            $choices[] = $current;
            sort($choices);
        }

        return $choices;
    }

    /**
     * The reading list item this video is, while it is still to watch. Its
     * end is a celebration rather than the countdown, wherever it was opened
     * from.
     */
    #[Computed]
    public function readingListItem(): ?ReadingListItem
    {
        return ReadingListItem::query()
            ->pending()
            ->where('youtube_video_id', $this->video->youtube_video_id)
            ->orderBy('position')
            ->first();
    }

    /**
     * Writes the video's end back to Personal Assistant, which takes it off
     * the videos page. Says whether Personal Assistant took it, for the modal
     * to tell you; if it did not, the item stays exactly where it was.
     */
    public function markReadingListWatched(ReadingListSync $sync): bool
    {
        // The modal answering this is only on the page while the item is
        // still to watch, so a re-render would take it away mid-sentence.
        $this->skipRender();

        $item = $this->readingListItem;

        if ($item === null) {
            return false;
        }

        try {
            $sync->markWatched($item);
        } catch (ReadingListException) {
            return false;
        }

        return true;
    }

    /**
     * Deliberately a link and never an autoplay. One explicit next video is
     * the only thing this app ever suggests.
     */
    #[Computed]
    public function nextUnwatched(): ?Video
    {
        return Video::query()
            ->inFeed()
            ->unwatched()
            ->where('channel_id', $this->video->channel_id)
            ->whereKeyNot($this->video->getKey())
            ->orderByDesc('published_at')
            ->first();
    }

    public function embedUrl(): string
    {
        return 'https://www.youtube-nocookie.com/embed/'.$this->video->youtube_video_id.'?'.http_build_query([
            // Since 2018 this limits end-screen suggestions to the same
            // channel rather than removing them, which is why the panel below
            // covers the end screen outright.
            'rel' => 0,
            'modestbranding' => 1,
            'playsinline' => 1,
            'iv_load_policy' => 3,
            'enablejsapi' => 1,
            'autoplay' => $this->shouldAutoplay() ? 1 : 0,
            // A part-watched video carries on where you stopped. Asked for
            // here rather than seeked to on ready, so the first frame you see
            // is the right one; the timeline is still there to go back.
            'start' => $this->video->isResumable() ? $this->video->resume_seconds : null,
            // The page's own origin, not APP_URL: the player posts its API
            // messages here, and one scheme or host out means the browser
            // drops them, so the video plays but ignores speed and events.
            'origin' => request()->getSchemeAndHttpHost(),
        ]);
    }

    /**
     * You chose this video, so it plays.
     *
     * Not the autoplay this app exists to avoid: that one chooses the next
     * video for you. A part-watched video plays too, from where you stopped.
     */
    public function shouldAutoplay(): bool
    {
        return (bool) config('calm-tube.player.autoplay')
            && ! $this->video->isUnavailable();
    }

    /**
     * Back to the list you came from, filtered the way you left it, as a full
     * page visit so a video just marked watched is gone from an unwatched
     * list rather than lingering in a cached grid.
     */
    public function returnUrl(): string
    {
        if ($this->returnsToVideos()) {
            return route('videos.index');
        }

        $filter = (string) session('calm-tube.feed.filter', 'all');
        $channel = (string) session('calm-tube.feed.channel', '');
        $sort = (string) session('calm-tube.feed.sort', 'newest');

        return route('feed', array_filter([
            'filter' => $filter === 'all' ? null : $filter,
            'channel' => $channel === '' ? null : $channel,
            'sort' => $sort === 'newest' ? null : $sort,
        ]));
    }

    public function returnLabel(): string
    {
        return $this->returnsToVideos() ? __('Back to videos') : __('Back to feed');
    }

    /**
     * Opened from the videos page, rather than from the feed.
     */
    private function returnsToVideos(): bool
    {
        return $this->from === 'videos';
    }

    public function watchOnYouTubeUrl(): string
    {
        return 'https://www.youtube.com/watch?v='.$this->video->youtube_video_id;
    }

    public function description(): HtmlString
    {
        return app(DescriptionRenderer::class)->toHtml($this->video->description, $this->video->duration_seconds);
    }

    /**
     * Read from the archived description, so a chapter list the uploader
     * edits later is never followed.
     *
     * @return list<array{seconds: int, time: string, title: string}>
     */
    #[Computed]
    public function chapters(): array
    {
        return app(DescriptionRenderer::class)->chapters($this->video->description, $this->video->duration_seconds);
    }
}; ?>

<section class="w-full px-4 pb-12 pt-3 lg:px-6" @if ($this->wantsSummary()) wire:init="summarize" @endif>
    {{-- As large as the viewport allows while staying whole: the width is
         capped by the height left over, so the player never runs off screen.
         The way back sits in the gutter beside it, where the pointer goes
         first, and an empty twin on the right keeps the player centred. It
         is also under the video, with its label, for smaller screens. --}}
    <div class="flex items-start justify-center gap-3">
        <div class="hidden shrink-0 sm:block">
            <flux:tooltip :content="$this->returnLabel()" position="right">
                <flux:button
                    :href="$this->returnUrl()"
                    wire:navigate
                    variant="subtle"
                    size="sm"
                    icon="arrow-left"
                    square
                    :aria-label="$this->returnLabel()"
                />
            </flux:tooltip>
        </div>

        <div
            class="min-w-0 flex-1"
            style="max-width: min(100%, calc((100dvh - 1.5rem) * 16 / 9));"
        >
            @if ($this->video->isUnavailable())
                <div class="flex aspect-video w-full flex-col items-center justify-center rounded-xl border border-zinc-200 bg-zinc-50 p-8 text-center dark:border-zinc-700 dark:bg-zinc-900">
                    <flux:heading size="lg">{{ __('This video is no longer available on YouTube.') }}</flux:heading>

                    <flux:text class="mt-2">
                        {{ __('What was archived here is kept below.') }}
                    </flux:text>
                </div>
            @else
                {{-- wire:ignore matters here. Marking the video watched re-renders
                     the component, and without it Livewire's morph would put the
                     panels back to hidden the instant the video ended. --}}
                <div
                    wire:ignore
                    id="calm-stage"
                    class="relative aspect-video w-full overflow-hidden rounded-xl bg-black shadow-xl"
                    data-return-url="{{ $this->returnUrl() }}"
                    data-playback-rate="{{ $this->video->channel->effective_playback_rate }}"
                    data-countdown-seconds="{{ config('calm-tube.player.countdown_seconds') }}"
                    data-mask-seconds="{{ config('calm-tube.player.end_card_mask_seconds') }}"
                    data-outro-seconds="{{ $this->outroSeconds() }}"
                    data-seek-seconds="{{ config('calm-tube.player.seek_seconds') }}"
                    data-autoplay="{{ $this->shouldAutoplay() ? 1 : 0 }}"
                    data-not-embeddable="{{ $this->video->isNotEmbeddable() ? 1 : 0 }}"
                    data-celebrate="{{ $this->readingListItem ? 1 : 0 }}"
                    data-finish-percent="{{ $this->readingListItem ? config('calm-tube.reading_list.finished_at_percent') : 0 }}"
                    data-iframe-api="{{ config('calm-tube.player.iframe_api_url') }}"
                >
                    <iframe
                        id="calm-player"
                        class="absolute inset-0 size-full"
                        src="{{ $this->embedUrl() }}"
                        title="{{ $this->video->title }}"
                        frameborder="0"
                        allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                        allowfullscreen
                    ></iframe>

                    {{-- Transparent, and only for the last seconds of the video:
                         it covers the end cards YouTube draws over the picture,
                         which no embed parameter can turn off. The control bar is
                         left exposed, and a click pauses rather than doing
                         nothing, so the one useful click on a video survives. --}}
                    <div
                        id="calm-mask"
                        class="absolute inset-x-0 bottom-14 top-0 z-5 hidden cursor-pointer"
                        aria-hidden="true"
                    ></div>

                    {{-- In the DOM from the start: built when the video ends, it
                         would appear a beat after YouTube's own end screen. --}}
                    <div
                        id="calm-ended"
                        class="absolute inset-0 z-10 hidden flex-col items-center justify-center gap-3 bg-zinc-950/95 p-8 text-center"
                    >
                        <flux:heading size="lg" class="text-white">{{ __('Finished.') }}</flux:heading>

                        <div class="mt-2 flex flex-col items-center gap-2">
                            <flux:button id="calm-back" variant="primary" size="sm">
                                {{ $this->returnLabel() }}
                            </flux:button>

                            @if ($this->nextUnwatched)
                                <flux:button
                                    :href="route('videos.watch', $this->nextUnwatched)"
                                    wire:navigate
                                    variant="subtle"
                                    size="sm"
                                    class="!text-white"
                                >
                                    <span class="line-clamp-1">
                                        {{ __('Next unwatched') }}: {{ $this->nextUnwatched->title }}
                                    </span>
                                </flux:button>
                            @endif

                            <flux:button id="calm-replay" variant="subtle" size="sm" class="!text-white">
                                {{ __('Replay') }}
                            </flux:button>
                        </div>
                    </div>

                    <div
                        id="calm-error"
                        class="absolute inset-0 z-10 hidden flex-col items-center justify-center gap-3 bg-zinc-950/95 p-8 text-center"
                    >
                        <flux:heading size="lg" class="text-white">
                            {{ __("This video can't be played here.") }}
                        </flux:heading>

                        <flux:button href="{{ $this->watchOnYouTubeUrl() }}" target="_blank" rel="noopener noreferrer" variant="primary" size="sm">
                            {{ __('Open on YouTube') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </div>

        <div class="hidden w-8 shrink-0 sm:block" aria-hidden="true"></div>
    </div>

    <div class="mx-auto mt-5 w-full max-w-5xl">
        <flux:heading size="xl" level="1">{{ $this->video->title }}</flux:heading>

        <div class="mt-2 flex flex-wrap items-center gap-2">
            <img
                src="{{ route('avatars.show', $this->video->channel) }}"
                alt=""
                class="size-6 rounded-full bg-zinc-200 object-cover dark:bg-zinc-700"
            />

            <flux:text>{{ $this->video->channel->display_name }}</flux:text>
            <flux:text>·</flux:text>
            <flux:text>{{ $this->video->published_at->diffForHumans() }}</flux:text>

            @if ($this->video->duration_for_humans)
                <flux:text>·</flux:text>
                <flux:text class="tabular-nums">{{ $this->video->duration_for_humans }}</flux:text>
            @endif

            @if ($this->video->live_status !== App\Enums\LiveStatus::None && $this->video->scheduled_start_at)
                <flux:text>·</flux:text>
                <flux:text>{{ __('Scheduled for') }} {{ $this->video->scheduled_start_at->toFormattedDateString() }}</flux:text>
            @endif
        </div>

        <div class="mt-5 flex flex-wrap items-center gap-2">
            <flux:button :href="$this->returnUrl()" wire:navigate variant="subtle" size="sm" icon="arrow-left">
                {{ $this->returnLabel() }}
            </flux:button>

            <flux:button wire:click="toggleWatched" size="sm" variant="subtle">
                {{ $this->video->isWatched() ? __('Mark as unwatched') : __('Mark as watched') }}
            </flux:button>

            @unless ($this->video->isWatched())
                <flux:button
                    wire:click="toggleSavedForLater"
                    size="sm"
                    variant="subtle"
                    :icon="$this->video->isSavedForLater() ? 'bookmark-slash' : 'bookmark'"
                >
                    {{ $this->video->isSavedForLater() ? __('Remove from saved') : __('Save for later') }}
                </flux:button>
            @endunless

            <a
                href="{{ $this->watchOnYouTubeUrl() }}"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-white"
            >
                {{ __('Open on YouTube') }}
                <flux:icon.arrow-top-right-on-square variant="micro" />
            </a>

            <div class="flex items-center gap-2 sm:ms-auto">
                <flux:text size="sm" id="calm-outro-label">{{ __('Finish early') }}</flux:text>

                <flux:select
                    wire:model.live="outroSeconds"
                    size="sm"
                    class="max-w-40"
                    aria-labelledby="calm-outro-label"
                >
                    <flux:select.option value="">{{ __('At the end') }}</flux:select.option>

                    @foreach ($this->outroChoices() as $seconds)
                        <flux:select.option value="{{ $seconds }}">{{ __(':n s before', ['n' => $seconds]) }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="flex items-center gap-2">
                <flux:text size="sm" id="calm-speed-label">{{ __('Speed') }}</flux:text>

                <flux:select
                    wire:model.live="playbackRate"
                    size="sm"
                    class="max-w-40"
                    aria-labelledby="calm-speed-label"
                >
                    <flux:select.option value="">{{ __('Normal speed') }}</flux:select.option>

                    @foreach (config('calm-tube.player.playback_rates') as $rate)
                        @continue ($rate === 1.0)

                        <flux:select.option value="{{ $rate }}">{{ $rate }}×</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>

        <flux:text size="sm" class="mt-2 block">
            @if ($this->video->channel->playback_rate !== null)
                {{ __('Every video from') }} {{ $this->video->channel->display_name }}
                {{ __('plays at') }} {{ $this->video->channel->effective_playback_rate }}×.
            @else
                {{ __('Speed applies to every video from this channel.') }}
            @endif

            @if ($this->video->channel->outro_seconds !== null)
                {{ __('Finishes :n seconds before the end, to skip the outro.', ['n' => $this->video->channel->outro_seconds]) }}
            @endif
        </flux:text>

        @if ($this->video->isWatched())
            <flux:text size="sm" class="mt-2 block">
                {{ __('Watched') }} {{ $this->video->watched_at->diffForHumans() }}
            </flux:text>
        @endif

        <livewire:video-notes :video="$this->video" :wire:key="'notes-'.$this->video->id" />

        @if ($this->chapters !== [])
            <div x-data="{ expanded: false }" class="mt-6 border-t border-zinc-200 pt-6 dark:border-zinc-700">
                <flux:button x-on:click="expanded = ! expanded" size="xs" variant="subtle">
                    <span x-text="expanded ? '{{ __('Hide chapters') }}' : '{{ __('Show chapters') }}'">{{ __('Show chapters') }}</span>
                </flux:button>

                <ol x-show="expanded" x-cloak class="mt-4 space-y-1 text-sm text-zinc-600 dark:text-zinc-300">
                    @foreach ($this->chapters as $chapter)
                        <li class="flex gap-3">
                            <button
                                type="button"
                                data-calm-seek="{{ $chapter['seconds'] }}"
                                class="w-16 shrink-0 cursor-pointer text-start font-medium underline underline-offset-2 tabular-nums"
                            >{{ $chapter['time'] }}</button>
                            <span>{{ $chapter['title'] }}</span>
                        </li>
                    @endforeach
                </ol>
            </div>
        @endif

        {{-- Two sentences on what the video covers, from the archived
             description, for channels switched on for it. It describes; it
             never says whether the video is worth watching. --}}
        @if ($this->video->description_summary)
            <div class="mt-6 border-t border-zinc-200 pt-6 dark:border-zinc-700">
                <flux:heading size="sm">{{ __('Summary') }}</flux:heading>
                <flux:text class="mt-1">{{ $this->video->description_summary }}</flux:text>
            </div>
        @endif

        {{-- Closed until asked for. A description is mostly links out —
             sponsors, socials, the author's other videos — and none of that
             should be in front of you while you are deciding what to watch. --}}
        @if ($this->video->description)
            <div x-data="{ expanded: false }" class="mt-6 border-t border-zinc-200 pt-6 dark:border-zinc-700">
                <flux:button x-on:click="expanded = ! expanded" size="xs" variant="subtle">
                    <span x-text="expanded ? '{{ __('Hide description') }}' : '{{ __('Show description') }}'">{{ __('Show description') }}</span>
                </flux:button>

                <div
                    x-show="expanded"
                    x-cloak
                    class="mt-4 whitespace-pre-line text-sm text-zinc-600 dark:text-zinc-300"
                >{!! $this->description() !!}</div>
            </div>
        @endif
    </div>

    {{-- Fixed to the viewport rather than to the player, so it is seen however
         far down the page you have scrolled, and ignored by Livewire so that
         marking the video watched cannot wipe it out mid-countdown. --}}
    <div
        wire:ignore
        id="calm-countdown"
        class="fixed inset-0 z-50 hidden items-center justify-center bg-zinc-950/60 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        aria-labelledby="calm-countdown-title"
    >
        <div class="w-full max-w-sm rounded-2xl border border-zinc-200 bg-white p-8 text-center shadow-2xl dark:border-zinc-700 dark:bg-zinc-900">
            <flux:heading size="lg" id="calm-countdown-title">
                {{ __('Returning to your videos in') }}
            </flux:heading>

            <p class="mt-4 text-6xl font-semibold tabular-nums text-zinc-900 dark:text-white">
                <span id="calm-countdown-seconds">{{ config('calm-tube.player.countdown_seconds') }}</span>
            </p>

            <flux:text class="mt-4">
                {{ __('Stay on this page to keep the countdown from finishing.') }}
            </flux:text>

            <div class="mt-6 flex flex-col gap-2">
                <flux:button id="calm-go-now" variant="primary">
                    {{ __('Go now') }}
                </flux:button>

                <flux:button id="calm-stay" variant="subtle">
                    {{ __('Stay here') }}
                </flux:button>
            </div>
        </div>
    </div>

    {{-- In place of the countdown when the video is on your reading list.
         Nothing leaves the page by itself: writing it back to Personal
         Assistant is your click, and so is where you go next. Ignored by
         Livewire, like the countdown, so the re-render that marks the video
         watched cannot close it. --}}
    @if ($this->readingListItem)
        <div
            wire:ignore
            id="calm-celebrate"
            class="fixed inset-0 z-50 hidden items-center justify-center bg-zinc-950/60 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="calm-celebrate-title"
        >
            <div class="w-full max-w-sm rounded-2xl border border-zinc-200 bg-white p-8 text-center shadow-2xl dark:border-zinc-700 dark:bg-zinc-900">
                <p class="text-5xl" aria-hidden="true">🎉</p>

                <flux:heading size="lg" id="calm-celebrate-title" class="mt-4">
                    {{ __("Nice one, that's one off the list!") }}
                </flux:heading>

                <flux:text class="mt-3 font-medium text-zinc-800 dark:text-white">
                    {{ $this->readingListItem->title }}
                </flux:text>

                <flux:text id="calm-celebrate-saving" class="mt-6 flex items-center justify-center gap-2">
                    <flux:icon.arrow-path variant="micro" class="animate-spin" />
                    {{ __('Marking it as watched in Personal Assistant') }}…
                </flux:text>

                <div id="calm-celebrate-saved" class="mt-6 hidden flex-col gap-2">
                    <flux:text>{{ __("Marked as watched. It's off your videos page.") }}</flux:text>

                    <flux:button :href="route('videos.index')" wire:navigate variant="primary" class="mt-2">
                        {{ __('Back to videos') }}
                    </flux:button>

                    <flux:button id="calm-celebrate-dismiss" variant="subtle">
                        {{ __('Close') }}
                    </flux:button>
                </div>

                <div id="calm-celebrate-failed" class="mt-6 hidden flex-col gap-2">
                    <flux:text class="text-red-600 dark:text-red-400">
                        {{ __("Personal Assistant didn't take it, so it's still on your list. Try again later.") }}
                    </flux:text>

                    <flux:button id="calm-celebrate-retry" variant="primary" class="mt-2">
                        {{ __('Try again') }}
                    </flux:button>

                    <flux:button id="calm-celebrate-close" variant="subtle">
                        {{ __('Close') }}
                    </flux:button>
                </div>
            </div>
        </div>
    @endif
</section>

@script
<script>
    const stage = document.getElementById('calm-stage');
    const frame = document.getElementById('calm-player');
    const ended = document.getElementById('calm-ended');
    const errored = document.getElementById('calm-error');
    const modal = document.getElementById('calm-countdown');
    const celebration = document.getElementById('calm-celebrate');

    if (frame && stage) {
        const reveal = (panel) => panel?.classList.replace('hidden', 'flex');
        const conceal = (panel) => panel?.classList.replace('flex', 'hidden');

        // Everything below listens on the document or the window, which both
        // outlive a wire:navigate visit; leaving the page takes it all down.
        const listening = new AbortController();
        const signal = listening.signal;
        document.addEventListener('livewire:navigating', () => listening.abort(), { once: true });

        const mask = document.getElementById('calm-mask');
        const returnUrl = stage.dataset.returnUrl;
        const total = Number(stage.dataset.countdownSeconds || 5);
        const maskFrom = Number(stage.dataset.maskSeconds || 0);
        let outro = Number(stage.dataset.outroSeconds || 0);
        const seekStep = Number(stage.dataset.seekSeconds || 10);
        const autoplay = stage.dataset.autoplay === '1';
        // Told so by an earlier player error or by the nightly recheck; the
        // first time it plays clears it.
        let notEmbeddable = stage.dataset.notEmbeddable === '1';
        const celebrate = stage.dataset.celebrate === '1' && celebration !== null;
        const finishPercent = Number(stage.dataset.finishPercent || 0);
        let rate = Number(stage.dataset.playbackRate || 1);
        let player = null;
        let watching = null;
        let recording = null;

        // Set once the outro is reached. The plug plays on under the
        // countdown rather than being cut off, and a video that is already
        // over must not start saving a resume point again.
        let finishedEarly = false;

        let countdown = null;

        const stopCountdown = () => {
            clearTimeout(countdown);
            countdown = null;
            conceal(modal);
        };

        const leaveNow = () => {
            stopCountdown();
            window.location.assign(returnUrl);
        };

        const startCountdown = () => {
            const label = document.getElementById('calm-countdown-seconds');
            let remaining = total;

            clearTimeout(countdown);
            reveal(modal);

            const tick = () => {
                if (label) {
                    label.textContent = remaining;
                }

                if (remaining <= 0) {
                    leaveNow();

                    return;
                }

                remaining--;
                countdown = setTimeout(tick, 1000);
            };

            tick();
        };

        // A reading list video ends here rather than in the countdown, and
        // finishing it is what marks it watched in Personal Assistant: once
        // per viewing, with leaving still up to you.
        let celebrated = false;

        const recordReadingList = async () => {
            const saving = document.getElementById('calm-celebrate-saving');
            const failed = document.getElementById('calm-celebrate-failed');

            conceal(failed);
            saving?.classList.replace('hidden', 'flex');

            const saved = await $wire.markReadingListWatched();

            saving?.classList.replace('flex', 'hidden');
            reveal(document.getElementById(saved ? 'calm-celebrate-saved' : 'calm-celebrate-failed'));
        };

        const showCelebration = () => {
            if (celebrated) {
                return;
            }

            celebrated = true;
            reveal(celebration);
            recordReadingList();
        };

        const closeCelebration = () => conceal(celebration);

        document.getElementById('calm-celebrate-dismiss')?.addEventListener('click', closeCelebration);
        document.getElementById('calm-celebrate-close')?.addEventListener('click', closeCelebration);
        celebration?.addEventListener('click', (event) => {
            if (event.target === celebration) {
                closeCelebration();
            }
        });

        const retry = document.getElementById('calm-celebrate-retry');

        retry?.addEventListener('click', async () => {
            retry.setAttribute('disabled', '');
            await recordReadingList();
            retry.removeAttribute('disabled');
        });

        // Every way out of the countdown other than letting it finish.
        document.getElementById('calm-stay')?.addEventListener('click', stopCountdown);
        document.getElementById('calm-go-now')?.addEventListener('click', leaveNow);
        document.getElementById('calm-back')?.addEventListener('click', leaveNow);
        modal?.addEventListener('click', (event) => {
            if (event.target === modal) {
                stopCountdown();
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && countdown !== null) {
                stopCountdown();
            }

            if (event.key === 'Escape' && celebration?.classList.contains('flex')) {
                closeCelebration();
            }
        }, { signal });

        const isTyping = (element) =>
            element instanceof HTMLElement &&
            (element.isContentEditable ||
                ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName));

        const boot = () => {
            // Polled rather than scheduled: the remaining time moves with
            // seeking and with playback speed, and a check twice a second is
            // cheaper than getting either of those wrong.
            const watchForEndCards = () => {
                clearInterval(watching);

                if (maskFrom <= 0 && outro <= 0 && finishPercent <= 0) {
                    return;
                }

                watching = setInterval(() => {
                    const duration = player.getDuration();
                    const left = duration - player.getCurrentTime();

                    if (maskFrom > 0) {
                        left > 0 && left <= maskFrom ? reveal(mask) : conceal(mask);
                    }

                    if (outro > 0 && ! finishedEarly && left > 0 && left <= outro) {
                        finishedEarly = true;
                        finish();
                    }

                    // The last few percent of a reading list video are
                    // usually credits; it counts as finished before them.
                    if (finishPercent > 0 && ! finishedEarly && duration > 0
                        && player.getCurrentTime() / duration >= finishPercent / 100) {
                        finishedEarly = true;
                        finish();
                    }
                }, 500);
            };

            const stopWatching = () => {
                clearInterval(watching);
                watching = null;
                conceal(mask);
            };

            // Ten seconds is the most this can cost you, and it is the same
            // write every time, so it stays one row rather than a history.
            const recordProgress = () => {
                clearInterval(recording);

                if (finishedEarly) {
                    return;
                }

                recording = setInterval(() => {
                    $wire.saveProgress(Math.floor(player.getCurrentTime()));
                }, 10000);
            };

            const stopRecording = (save = true) => {
                clearInterval(recording);
                recording = null;

                if (save && ! finishedEarly) {
                    $wire.saveProgress(Math.floor(player.getCurrentTime()));
                }
            };

            // The video is over, whether YouTube says so or the channel's
            // outro has started. markWatched clears the resume point, so
            // nothing may write one back after it.
            const finish = () => {
                // A fullscreen player would sit above the modal.
                if (document.fullscreenElement) {
                    document.exitFullscreen?.();
                }

                stopRecording(false);
                $wire.markWatched();
                celebrate ? showCelebration() : startCountdown();
            };

            const applyRate = () => {
                if (rate !== 1) {
                    player.setPlaybackRate(rate);
                }
            };

            // The embed parameter asks; this asks again, because a browser
            // that blocked the first attempt may allow one made from a page
            // the viewer has already clicked on. If it refuses, the poster
            // stays up and the play button is where it always was.
            const start = () => {
                applyRate();

                if (autoplay) {
                    player.playVideo();
                }
            };

            player = new YT.Player(frame, {
                events: {
                    onReady: start,
                    onStateChange(event) {
                        if (event.data === YT.PlayerState.PLAYING) {
                            if (notEmbeddable) {
                                notEmbeddable = false;
                                $wire.markEmbeddable();
                            }

                            // Playing on through the outro is expected, and
                            // must not call off the countdown it started.
                            if (! finishedEarly) {
                                conceal(ended);
                                stopCountdown();
                            }

                            watchForEndCards();
                            recordProgress();
                            // YouTube resets the rate when a video actually
                            // starts, so asking once on ready is not enough.
                            applyRate();
                        }

                        if (event.data === YT.PlayerState.PAUSED) {
                            // Paused inside the masked stretch, the picture
                            // should be yours to look at.
                            stopWatching();
                            stopRecording();
                        }

                        if (event.data === YT.PlayerState.ENDED) {
                            stopWatching();
                            reveal(ended);
                            finish();
                        }
                    },
                    onError(event) {
                        // 100 is removed or private; 101 and 150 are embedding
                        // disabled by the owner.
                        if (event.data === 100) {
                            $wire.markUnavailable();
                        } else if (event.data === 101 || event.data === 150) {
                            notEmbeddable = true;
                            $wire.markNotEmbeddable();
                        }

                        stopCountdown();
                        stopWatching();
                        stopRecording(false);
                        reveal(errored);
                    },
                },
            });

            // Changing the speed applies to what you are watching right now,
            // not only to the next video from this channel.
            $wire.on('playback-rate-changed', (event) => {
                rate = Number(event.rate ?? 1);
                player.setPlaybackRate(rate);
            });

            // Set while the plug is playing, this finishes the video there and
            // then, which is the point of setting it.
            $wire.on('outro-changed', (event) => {
                outro = Number(event.seconds ?? 0);

                if (player.getPlayerState() === YT.PlayerState.PLAYING) {
                    watchForEndCards();
                }
            });

            // Clicking the picture is how you pause a video; the mask must
            // not take that away, only the end cards underneath it.
            mask?.addEventListener('click', () => player.pauseVideo());

            // Closing the tab mid-video is the ordinary way to leave one.
            window.addEventListener('pagehide', () => stopRecording(), { signal });

            // The other way is a link, and wire:navigate fires no pagehide.
            // Left running, the timers outlive the page: the player keeps
            // reporting the moment you left, so every return visit would be
            // overwritten with it ten seconds at a time. Not on the signal,
            // which is aborted by an earlier listener for this same event.
            // Only a playing video has a new position; pausing saved the rest.
            document.addEventListener('livewire:navigating', () => {
                stopCountdown();
                stopWatching();
                stopRecording(recording !== null);
                player.destroy?.();
            }, { once: true });

            document.getElementById('calm-replay')?.addEventListener('click', () => {
                stopCountdown();
                conceal(ended);
                finishedEarly = false;
                celebrated = false;
                $wire.clearProgress();
                player.seekTo(0);
                player.playVideo();
            });

            // The player's own shortcuts only work while it has the focus,
            // which it takes the moment you click it and never gives back.
            // Handing the focus straight back to the page means the keys
            // below work however you last touched the video.
            window.addEventListener('blur', () => {
                setTimeout(() => {
                    if (document.activeElement === frame) {
                        frame.blur();
                        window.focus();
                    }
                }, 0);
            }, { signal });

            const seekBy = (seconds) => {
                const to = player.getCurrentTime() + seconds;

                player.seekTo(Math.max(0, Math.min(to, player.getDuration() - 1)), true);
            };

            const togglePlaying = () => {
                player.getPlayerState() === YT.PlayerState.PLAYING
                    ? player.pauseVideo()
                    : player.playVideo();
            };

            const toggleFullscreen = () => {
                document.fullscreenElement
                    ? document.exitFullscreen?.()
                    : frame.requestFullscreen?.();
            };

            // Where the player is, for a note pinned to the current time.
            window.calmCurrentTime = () => Math.floor(player.getCurrentTime?.() ?? 0);
            signal.addEventListener('abort', () => delete window.calmCurrentTime);

            // Timestamps in the description, the chapter list and your notes. Delegated,
            // because Livewire re-renders the description beneath us.
            document.addEventListener('click', (event) => {
                const target = event.target instanceof Element ? event.target.closest('[data-calm-seek]') : null;

                if (! target || typeof player.seekTo !== 'function') {
                    return;
                }

                event.preventDefault();
                player.seekTo(Number(target.dataset.calmSeek), true);
                player.playVideo();
            }, { signal });

            document.addEventListener('keydown', (event) => {
                if (event.metaKey || event.ctrlKey || event.altKey || isTyping(event.target)) {
                    return;
                }

                // The countdown has the page; Esc is the only key it answers.
                if (countdown !== null || typeof player.getPlayerState !== 'function') {
                    return;
                }

                const actions = {
                    ' ': togglePlaying,
                    k: togglePlaying,
                    ArrowLeft: () => seekBy(-seekStep),
                    ArrowRight: () => seekBy(seekStep),
                    f: toggleFullscreen,
                    m: () => (player.isMuted() ? player.unMute() : player.mute()),
                    // Exactly what the speed select does, saved on the channel.
                    '<': () => $wire.stepPlaybackRate(-1),
                    '>': () => $wire.stepPlaybackRate(1),
                };

                const action = actions[event.key];

                if (action) {
                    // Space would otherwise scroll the page or press whichever
                    // button was last clicked.
                    event.preventDefault();
                    action();
                }
            }, { signal });
        };

        if (window.YT && window.YT.Player) {
            boot();
        } else {
            // The API script itself must come from youtube.com even though the
            // player is hosted on youtube-nocookie.com.
            window.onYouTubeIframeAPIReady = boot;

            if (! document.getElementById('youtube-iframe-api')) {
                const tag = document.createElement('script');
                tag.id = 'youtube-iframe-api';
                tag.src = stage.dataset.iframeApi || 'https://www.youtube.com/iframe_api';
                document.head.appendChild(tag);
            }
        }
    }
</script>
@endscript
