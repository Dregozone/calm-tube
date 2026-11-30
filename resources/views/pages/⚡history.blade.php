<?php

use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * What you actually watched, looking backwards only. It describes and never
 * nudges: no streaks, no goals, no comparisons, and nothing that suggests a
 * video.
 */
new #[Title('History')] class extends Component
{
    use WithPagination;

    /** days | months */
    #[Url]
    public string $view = 'days';

    public function updatedView(): void
    {
        $this->resetPage();
    }

    #[On('video-unwatched')]
    #[On('feed-changed')]
    public function historyChanged(): void
    {
        // Re-renders, so a video un-watched from its card leaves the list.
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        if ($this->view === 'months') {
            return ['months' => $this->months()];
        }

        $videos = $this->videos();

        return [
            'videos' => $videos,
            'days' => $this->byDay($videos->getCollection()),
        ];
    }

    /**
     * Every channel, followed or not: what you watched stays watched.
     *
     * @return LengthAwarePaginator<int, Video>
     */
    private function videos(): LengthAwarePaginator
    {
        return Video::query()
            ->watched()
            ->with('channel')
            ->withExists('notes')
            ->orderByDesc('watched_at')
            ->orderByDesc('id')
            ->paginate((int) config('calm-tube.feed.per_page'));
    }

    /**
     * The page's videos under "Today", "Yesterday", or the date, in the app's
     * timezone.
     *
     * @param  Collection<int, Video>  $videos
     * @return Collection<string, Collection<int, Video>>
     */
    private function byDay(Collection $videos): Collection
    {
        $timezone = (string) config('app.timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return $videos->groupBy(function (Video $video) use ($today, $timezone): string {
            /** @var CarbonImmutable $watchedAt */
            $watchedAt = $video->watched_at;
            $day = $watchedAt->setTimezone($timezone)->startOfDay();

            return match (true) {
                $day->equalTo($today) => __('Today'),
                $day->equalTo($today->subDay()) => __('Yesterday'),
                $day->year === $today->year => $day->format('l j M'),
                default => $day->format('l j M Y'),
            };
        });
    }

    /**
     * Each month you watched anything in, newest first: how many videos, how
     * long they run (their length, not the time at your channel's speed) and
     * the channels you watched most.
     *
     * @return list<array{label: string, count: int, total: string, channels: list<array{name: string, count: int}>}>
     */
    private function months(): array
    {
        $timezone = (string) config('app.timezone');

        return Video::query()
            ->watched()
            ->with('channel')
            ->get(['id', 'channel_id', 'watched_at', 'duration_seconds'])
            ->groupBy(function (Video $video) use ($timezone): string {
                /** @var CarbonImmutable $watchedAt */
                $watchedAt = $video->watched_at;

                return $watchedAt->setTimezone($timezone)->format('Y-m');
            })
            ->sortKeysDesc()
            ->map(fn (Collection $videos, string $month): array => [
                'label' => CarbonImmutable::createFromFormat('!Y-m', $month, $timezone)?->format('F Y') ?? $month,
                'count' => $videos->count(),
                'total' => $this->hoursAndMinutes((int) $videos->sum('duration_seconds')),
                'channels' => $videos
                    ->countBy('channel_id')
                    ->sortDesc()
                    ->take(3)
                    ->map(fn (int $count, int $channelId): array => [
                        'name' => $videos->firstWhere('channel_id', $channelId)?->channel->display_name ?? __('A deleted channel'),
                        'count' => $count,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    private function hoursAndMinutes(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? __(':h h :m min', ['h' => $hours, 'm' => $minutes])
            : __(':m min', ['m' => $minutes]);
    }
}; ?>

<section class="w-full">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('History') }}</flux:heading>

            <flux:text class="mt-1">
                {{ __('What you have watched, most recent first.') }}
            </flux:text>
        </div>

        <flux:radio.group wire:model.live="view" variant="segmented" size="sm">
            <flux:radio value="days">{{ __('By day') }}</flux:radio>
            <flux:radio value="months">{{ __('By month') }}</flux:radio>
        </flux:radio.group>
    </div>

    @if ($view === 'months')
        @if ($months === [])
            <div class="mt-16 text-center">
                <flux:heading size="lg">{{ __('Nothing watched yet.') }}</flux:heading>
            </div>
        @else
            <flux:text size="sm" class="mt-5">
                {{ __('Time is each video\'s length, not the time it took at your channel\'s speed.') }}
            </flux:text>

            <div class="mt-3 divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($months as $month)
                    <div class="py-4" wire:key="month-{{ $month['label'] }}">
                        <flux:heading size="lg">{{ $month['label'] }}</flux:heading>

                        <flux:text class="mt-1">
                            {{ trans_choice(':count video|:count videos', $month['count'], ['count' => $month['count']]) }}
                            · {{ $month['total'] }}
                        </flux:text>

                        <flux:text size="sm" class="mt-1">
                            {{ __('Most watched:') }}
                            @foreach ($month['channels'] as $channel)
                                {{ $channel['name'] }} ({{ $channel['count'] }})@if (! $loop->last), @endif
                            @endforeach
                        </flux:text>
                    </div>
                @endforeach
            </div>
        @endif
    @elseif ($videos->isEmpty())
        <div class="mt-16 text-center">
            <flux:heading size="lg">{{ __('Nothing watched yet.') }}</flux:heading>
        </div>
    @else
        @foreach ($days as $day => $dayVideos)
            <flux:heading size="lg" class="mt-8" wire:key="day-{{ $day }}">{{ $day }}</flux:heading>

            <x-video-grid class="mt-3">
                @foreach ($dayVideos as $video)
                    <livewire:video-card :video="$video" :wire:key="'card-'.$video->id" />
                @endforeach
            </x-video-grid>
        @endforeach

        <x-pager :paginator="$videos" class="mt-8" />
    @endif

    <livewire:channel-editor />
</section>
