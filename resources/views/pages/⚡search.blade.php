<?php

use App\Models\Channel;
use App\Models\Video;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Finding something you already archived: the archived titles and
 * descriptions of every channel, followed or not, and your notes on them. Never YouTube itself, and
 * never an order the app works out: newest first, always.
 */
new #[Title('Search')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $q = '';

    /** A YouTube channel id, or empty for every channel. */
    #[Url]
    public string $channel = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    #[On('feed-changed')]
    public function feedChanged(): void
    {
        // Re-renders so a video hidden from its card leaves the results.
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $channels = Channel::query()->whereHas('videos')->orderBy('title')->get();

        return [
            'videos' => $this->terms() === [] ? null : $this->results(),
            'channels' => $channels,
            'selectedChannel' => $channels->firstWhere('youtube_channel_id', $this->channel),
        ];
    }

    /**
     * @return list<string>
     */
    private function terms(): array
    {
        return array_values(array_filter(preg_split('/\s+/u', trim($this->q)) ?: [], fn (string $term): bool => $term !== ''));
    }

    /**
     * Every word must appear, in the title, the description or one of your
     * notes on the video. LIKE is plenty
     * at this size, and behaves the same on SQLite and MySQL; `!` is the
     * escape character because a backslash means different things to each.
     *
     * @return LengthAwarePaginator<int, Video>
     */
    private function results(): LengthAwarePaginator
    {
        $query = Video::query()
            ->viewable()
            ->with('channel')
            ->withExists('notes')
            ->when($this->channel !== '', fn (Builder $query): Builder => $query
                ->whereHas('channel', fn (Builder $channelQuery): Builder => $channelQuery
                    ->where('youtube_channel_id', $this->channel)));

        // LIKE ignores case on MySQL and SQLite but not on Postgres, where ILIKE does the same job
        $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        foreach ($this->terms() as $term) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

            $query->where(fn (Builder $termQuery): Builder => $termQuery
                ->whereRaw("title {$like} ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("description {$like} ? ESCAPE '!'", [$pattern])
                ->orWhereHas('notes', fn (Builder $noteQuery): Builder => $noteQuery
                    ->whereRaw("body {$like} ? ESCAPE '!'", [$pattern])));
        }

        return $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate((int) config('calm-tube.feed.per_page'));
    }
}; ?>

<section class="w-full">
    <flux:heading size="xl" level="1">{{ __('Search') }}</flux:heading>

    <flux:text class="mt-1">
        {{ __('The archived titles and descriptions of every channel you have kept, and your own notes, newest first.') }}
    </flux:text>

    <div class="mt-5 flex flex-wrap items-center gap-2">
        <div class="min-w-0 flex-1 basis-64">
            <flux:input
                wire:model.live.debounce.400ms="q"
                type="search"
                icon="magnifying-glass"
                placeholder="{{ __('Search your archive') }}"
                aria-label="{{ __('Search your archive') }}"
                autofocus
                data-calm-focus
            />
        </div>

        <flux:dropdown align="end">
            <flux:button size="sm" variant="ghost" icon="user-circle" icon:trailing="chevron-down">
                {{ $selectedChannel?->display_name ?? __('All channels') }}
            </flux:button>

            <flux:menu class="max-h-96 overflow-y-auto">
                <flux:menu.radio.group wire:model.live="channel">
                    <flux:menu.radio value="">{{ __('All channels') }}</flux:menu.radio>

                    @foreach ($channels as $option)
                        <flux:menu.radio value="{{ $option->youtube_channel_id }}">{{ $option->display_name }}</flux:menu.radio>
                    @endforeach
                </flux:menu.radio.group>
            </flux:menu>
        </flux:dropdown>
    </div>

    @if ($videos === null)
        {{-- Nothing typed yet, so nothing listed: this is not another feed. --}}
    @elseif ($videos->isEmpty())
        <div class="mt-16 text-center">
            <flux:heading size="lg">{{ __('Nothing in your archive matches “:q”.', ['q' => trim($q)]) }}</flux:heading>
        </div>
    @else
        <flux:text size="sm" class="mt-5">
            {{ trans_choice(':count video|:count videos', $videos->total(), ['count' => $videos->total()]) }}
        </flux:text>

        <x-video-grid class="mt-3">
            @foreach ($videos as $video)
                <livewire:video-card :video="$video" :wire:key="'card-'.$video->id" />
            @endforeach
        </x-video-grid>

        <x-pager :paginator="$videos" class="mt-8" />
    @endif

    <livewire:channel-editor />
</section>
