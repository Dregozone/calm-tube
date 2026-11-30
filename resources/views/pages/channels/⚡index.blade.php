<?php

use App\Enums\RefreshTrigger;
use App\Exceptions\YouTubeException;
use App\Jobs\RefreshChannel;
use App\Models\Channel;
use App\Services\YouTube\ChannelResolver;
use App\Services\YouTube\ImageArchiver;
use App\Support\RefreshResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Title('Channels')] class extends Component
{
    #[Validate('required|string|max:255')]
    public string $input = '';

    public ?int $deletingId = null;

    public bool $deleteOpen = false;

    public function addChannel(ChannelResolver $resolver): void
    {
        $this->validate();

        try {
            $channel = $resolver->resolve($this->input);
        } catch (YouTubeException $exception) {
            $this->addError('input', $exception->getMessage());

            return;
        } catch (ConnectionException) {
            $this->addError('input', "Couldn't reach YouTube. Check your connection and try again.");

            return;
        }

        $existing = Channel::query()
            ->where('youtube_channel_id', $channel->channelId)
            ->first();

        // Archived only for a reading list video until now; following it is
        // what turns it into one of yours.
        if ($existing !== null && ! $existing->is_followed) {
            $this->input = '';
            $existing->forceFill(['is_followed' => true, 'is_enabled' => true])->save();

            $result = RefreshChannel::dispatchSync($existing);

            session()->flash('status', sprintf(
                'Added %s. %s',
                $existing->display_name,
                $result instanceof RefreshResult ? $result->summary() : 'Nothing imported.'
            ));

            return;
        }

        if ($existing !== null) {
            $this->addError('input', $existing->is_enabled
                ? "You already follow {$existing->display_name}."
                : "{$existing->display_name} is already added but disabled.");

            return;
        }

        $created = Channel::create([
            'youtube_channel_id' => $channel->channelId,
            'title' => $channel->title,
            'handle' => $channel->handle,
            'avatar_url' => $channel->avatarUrl,
            'uploads_playlist_id' => $channel->uploadsPlaylistId,
        ]);

        $this->input = '';

        $avatarPath = app(ImageArchiver::class)->archiveAvatar($created);

        if ($avatarPath !== null) {
            $created->forceFill(['avatar_path' => $avatarPath])->save();
        }

        $result = RefreshChannel::dispatchSync($created);

        session()->flash('status', sprintf(
            'Added %s. %s',
            $created->display_name,
            $result instanceof RefreshResult ? $result->summary() : 'Nothing imported.'
        ));
    }

    /**
     * Disabling is the reversible half of removing a channel: nothing archived
     * is lost, the channel simply stops being refreshed and leaves the feed.
     */
    public function toggleEnabled(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);

        $channel->forceFill(['is_enabled' => ! $channel->is_enabled])->save();

        session()->flash('status', $channel->is_enabled
            ? "{$channel->display_name} is back in your feed."
            : "{$channel->display_name} is hidden from your feed. Nothing was deleted.");
    }

    /**
     * Silences one channel on the stopped-watching list for a whole window.
     */
    public function keep(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);
        $channel->forceFill(['dormant_kept_at' => now()])->save();

        session()->flash('status', "Keeping {$channel->display_name}. It won't be listed again for ".config('calm-tube.channels.dormant_after_days').' days.');
    }

    public function snooze(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);
        $channel->snooze();

        session()->flash('status', "{$channel->display_name} is snoozed until {$channel->snoozed_until?->format('D j M')}. What is already in your feed stays.");
    }

    public function wake(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);
        $channel->wake();

        session()->flash('status', "{$channel->display_name} is awake. Anything published while it slept stays out.");
    }

    /**
     * The editor lives in its own component so the feed can open it too; the
     * list only needs to re-render with what was saved.
     */
    #[On('channel-saved')]
    public function channelSaved(): void {}

    public function confirmDelete(int $channelId): void
    {
        $this->deletingId = $channelId;
        $this->deleteOpen = true;
    }

    /**
     * The only destructive action in the app, and the only one that loses
     * archived metadata for good.
     */
    public function delete(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);
        $name = $channel->display_name;

        $channel->delete();

        $this->deleteOpen = false;
        $this->deletingId = null;

        session()->flash('status', "Deleted {$name} and everything archived with it.");
    }

    #[Computed]
    public function deletingChannel(): ?Channel
    {
        if ($this->deletingId === null) {
            return null;
        }

        return Channel::query()
            ->withCount([
                'videos',
                'videos as watched_videos_count' => fn ($query) => $query->whereNotNull('watched_at'),
            ])
            ->find($this->deletingId);
    }

    public function refreshChannel(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);

        $result = RefreshChannel::dispatchSync($channel, RefreshTrigger::Manual);

        if (! $result instanceof RefreshResult) {
            return;
        }

        session()->flash('status', $result->isFailed()
            ? "{$channel->display_name}: {$result->errorMessage}"
            : "{$channel->display_name}: ".lcfirst($result->summary()));
    }

    public function refreshAll(): void
    {
        $results = Channel::query()->enabled()->get()
            ->map(fn (Channel $channel) => RefreshChannel::dispatchSync($channel))
            ->filter(fn ($result): bool => $result instanceof RefreshResult);

        session()->flash('status', RefreshResult::summarise($results));
    }

    /**
     * @return Collection<int, Channel>
     */
    public function with(): array
    {
        return [
            'channels' => Channel::query()
                ->followed()
                ->with('group')
                ->withCount([
                    'videos',
                    'videos as set_aside_count' => fn ($query) => $query->setAside(),
                    // Counted the way the feed counts, so the number on the
                    // row is the number of cards you would actually see.
                    'videos as unwatched_count' => fn ($query) => $query->viewable()->unsnoozed()->unwatched(),
                ])
                ->get()
                // By the name you see, which may be your own rather than
                // YouTube's, so a renamed channel sits where you look for it.
                ->sortBy(fn (Channel $channel): string => mb_strtolower($channel->display_name))
                ->values(),
            'dormant' => Channel::query()
                ->dormant(now()->subDays((int) config('calm-tube.channels.dormant_after_days')))
                ->get()
                ->sortBy(fn (Channel $channel): string => mb_strtolower($channel->display_name))
                ->values(),
        ];
    }
}; ?>

<section class="mx-auto w-full max-w-7xl px-4 py-8">
    <div class="flex items-start justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Channels') }}</flux:heading>

        @if ($channels->isNotEmpty())
            <flux:button wire:click="refreshAll" icon="arrow-path" variant="subtle" class="data-loading:opacity-50">
                {{ __('Refresh all') }}
            </flux:button>
        @endif
    </div>

    @if (session('status'))
        {{-- Flashed, so it is gone on the next request anyway: closing it
             only needs to hide it. --}}
        <flux:callout variant="secondary" class="mt-4" x-data="{ shown: true }" x-show="shown">
            {{ session('status') }}

            <x-slot name="controls">
                <flux:button
                    x-on:click="shown = false"
                    size="xs"
                    variant="subtle"
                    icon="x-mark"
                    title="{{ __('Close') }}"
                    aria-label="{{ __('Close') }}"
                />
            </x-slot>
        </flux:callout>
    @endif

    <div class="mt-6 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:heading size="lg">{{ __('Add a channel') }}</flux:heading>

        <form wire:submit="addChannel" class="mt-3 flex items-start gap-2">
            <flux:input
                wire:model="input"
                placeholder="{{ __('@handle, channel URL, or channel ID') }}"
                class="flex-1"
                data-calm-focus
            />

            <flux:button type="submit" variant="primary" class="data-loading:opacity-50">
                {{ __('Add') }}
            </flux:button>
        </form>

        @error('input')
            <flux:text class="mt-2 text-red-600 dark:text-red-400">{{ $message }}</flux:text>
        @enderror

        <flux:text size="sm" class="mt-2">
            {{ __('Paste any YouTube channel link, an @handle, or a link to one of its videos.') }}
        </flux:text>
    </div>

    {{-- The one suggestion the app makes, and only here: follow less. --}}
    @if ($dormant->isNotEmpty())
        <div class="mt-6 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading size="lg">
                {{ __('Nothing watched from these in :days days', ['days' => config('calm-tube.channels.dormant_after_days')]) }}
            </flux:heading>

            <flux:text size="sm" class="mt-1">
                {{ __('They kept publishing; you did not watch any of it. Disabling keeps everything archived.') }}
            </flux:text>

            <ul class="mt-3 divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($dormant as $quiet)
                    <li class="flex items-center gap-3 py-2" wire:key="dormant-{{ $quiet->id }}">
                        <img
                            src="{{ route('avatars.show', $quiet) }}"
                            alt=""
                            class="size-8 shrink-0 rounded-full bg-zinc-200 object-cover dark:bg-zinc-700"
                        />

                        <flux:text class="min-w-0 flex-1 truncate">{{ $quiet->display_name }}</flux:text>

                        <flux:button wire:click="keep({{ $quiet->id }})" size="sm" variant="subtle">
                            {{ __('Keep') }}
                        </flux:button>

                        <flux:button wire:click="toggleEnabled({{ $quiet->id }})" size="sm" icon="eye-slash">
                            {{ __('Disable') }}
                        </flux:button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($channels->isEmpty())
        <flux:text class="mt-8 block text-center">
            {{ __('You are not following any channels yet.') }}
        </flux:text>
    @else
        {{-- Filtered in the browser: the list is already here, so narrowing it
             needs no round trip. A * matches anything, so "big*think" works. --}}
        <div
            x-data="{
                search: '',
                names: @js($channels->map(fn ($channel) => mb_strtolower($channel->display_name.' '.$channel->handle))->all()),
                matches(name) {
                    const term = this.search.trim().toLowerCase();

                    if (term === '') {
                        return true;
                    }

                    const pattern = term.split('*')
                        .map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&'))
                        .join('.*');

                    return new RegExp(pattern).test(name);
                },
                get matching() {
                    return this.names.filter((name) => this.matches(name)).length;
                },
            }"
            class="mt-8"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:text size="sm">
                    {{ $channels->count() }} {{ Str::plural('channel', $channels->count()) }} ·
                    {{ $channels->where('is_enabled', true)->count() }} {{ __('enabled') }}
                    <span x-show="search.trim() !== ''" x-cloak>
                        · <span x-text="matching"></span> {{ __('matching') }}
                    </span>
                </flux:text>

                <div class="w-full sm:w-72">
                    <flux:input
                        x-model="search"
                        @keydown.escape="search = ''"
                        icon="magnifying-glass"
                        size="sm"
                        :placeholder="__('Filter channels')"
                        :aria-label="__('Filter channels')"
                        clearable
                    />
                </div>
            </div>

            <flux:text x-show="matching === 0" x-cloak class="mt-6 block text-center">
                {{ __('No channels match') }} “<span x-text="search.trim()"></span>”.
            </flux:text>

        <ul class="mt-3 gap-3 md:columns-2 xl:columns-3">
            @foreach ($channels as $channel)
                <li
                    class="mb-3 flex break-inside-avoid items-center gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 {{ $channel->is_enabled ? '' : 'opacity-60' }}"
                    wire:key="channel-{{ $channel->id }}"
                    x-show="matches(@js(mb_strtolower($channel->display_name.' '.$channel->handle)))"
                >
                    <img
                        src="{{ route('avatars.show', $channel) }}"
                        alt=""
                        class="size-10 shrink-0 rounded-full bg-zinc-200 object-cover dark:bg-zinc-700"
                    />

                    <div class="min-w-0 flex-1">
                        <a href="{{ route('channels.show', $channel) }}" wire:navigate class="hover:underline">
                            <flux:heading>{{ $channel->display_name }}</flux:heading>
                        </a>

                        <flux:text size="sm">
                            @if ($channel->unwatched_count > 0)
                                {{ $channel->unwatched_count.' '.__('unwatched') }}
                                · {{ $channel->videos_count }} {{ Str::plural('video', $channel->videos_count) }}
                            @else
                                {{ __('all caught up') }}
                                · {{ $channel->videos_count }} {{ Str::plural('video', $channel->videos_count) }}
                            @endif
                            @if ($channel->handle)
                                · {{ $channel->handle }}
                            @endif
                            @if ($channel->group)
                                · {{ $channel->group->name }}
                            @endif
                            @if ($channel->playback_rate !== null)
                                · {{ $channel->effective_playback_rate }}×
                            @endif
                            @if ($channel->outro_seconds !== null)
                                · {{ __('finishes :n s early', ['n' => $channel->outro_seconds]) }}
                            @endif
                            @if ($channel->isPickedWeekly())
                                · {{ __('picking :n a week', ['n' => $channel->sample_limit]) }}
                                ({{ $channel->set_aside_count }} {{ __('held or set aside') }})
                            @elseif ($channel->isSampled())
                                · {{ __('keeping :n a day', ['n' => $channel->sample_limit]) }}
                                ({{ $channel->set_aside_count }} {{ __('set aside') }})
                            @endif
                            @if ($channel->isSnoozed())
                                · {{ __('snoozed until :date', ['date' => $channel->snoozed_until->format('D j M')]) }}
                            @endif
                            @unless ($channel->is_enabled)
                                · {{ __('disabled, hidden from your feed') }}
                            @endunless
                        </flux:text>

                        @if ($channel->hasRefreshError())
                            <flux:text size="sm" class="mt-1 block text-red-600 dark:text-red-400">
                                {{ __('Last refresh failed') }} — {{ $channel->last_refresh_error }}
                            </flux:text>
                        @elseif ($channel->last_refreshed_at)
                            <flux:text size="sm" class="mt-1 block">
                                {{ __('Refreshed') }} {{ $channel->last_refreshed_at->diffForHumans() }}
                            </flux:text>
                        @endif
                    </div>

                    <flux:button
                        wire:click="refreshChannel({{ $channel->id }})"
                        icon="arrow-path"
                        variant="subtle"
                        size="sm"
                        class="data-loading:opacity-50"
                    >
                        <span class="hidden sm:inline">{{ __('Refresh') }}</span>
                    </flux:button>

                    <flux:dropdown position="bottom" align="end">
                        <flux:button
                            icon="ellipsis-horizontal"
                            variant="subtle"
                            size="sm"
                            aria-label="{{ __('Channel options') }}"
                        />

                        <flux:menu>
                            <flux:menu.item icon="pencil-square" x-on:click="$dispatch('edit-channel', { channelId: {{ $channel->id }} })">
                                {{ __('Edit') }}
                            </flux:menu.item>

                            @if ($channel->isSnoozed())
                                <flux:menu.item icon="sun" wire:click="wake({{ $channel->id }})">
                                    {{ __('Wake up') }}
                                </flux:menu.item>
                            @else
                                <flux:menu.item icon="moon" wire:click="snooze({{ $channel->id }})">
                                    {{ __('Snooze for :days days', ['days' => config('calm-tube.feed.snooze_days')]) }}
                                </flux:menu.item>
                            @endif

                            <flux:menu.item
                                :icon="$channel->is_enabled ? 'eye-slash' : 'eye'"
                                wire:click="toggleEnabled({{ $channel->id }})"
                            >
                                {{ $channel->is_enabled ? __('Disable') : __('Enable') }}
                            </flux:menu.item>

                            <flux:menu.separator />

                            <flux:menu.item icon="trash" variant="danger" wire:click="confirmDelete({{ $channel->id }})">
                                {{ __('Delete') }}
                            </flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                </li>
            @endforeach
        </ul>
        </div>
    @endif

    <livewire:channel-editor />

    <flux:modal wire:model.self="deleteOpen" class="w-full max-w-md">
        @if ($this->deletingChannel)
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">
                        {{ __('Delete') }} {{ $this->deletingChannel->display_name }}?
                    </flux:heading>

                    {{-- The counts are composed in one expression so the
                         numbers and their nouns cannot be split across lines. --}}
                    <flux:text class="mt-2">
                        {{ __('This permanently removes') }}
                        <strong>{{ $this->deletingChannel->videos_count.' '.Str::plural('archived video', $this->deletingChannel->videos_count) }}</strong>,
                        {{ __('including') }}
                        <strong>{{ $this->deletingChannel->watched_videos_count.' '.__('marked as watched') }}</strong>,
                        {{ __('along with every archived title and thumbnail. It cannot be undone.') }}
                    </flux:text>

                    <flux:text class="mt-3">
                        {{ __('To stop seeing this channel without losing any of that, disable it instead.') }}
                    </flux:text>
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:button wire:click="$set('deleteOpen', false)" variant="subtle">
                        {{ __('Cancel') }}
                    </flux:button>

                    @if ($this->deletingChannel->is_enabled)
                        <flux:button wire:click="toggleEnabled({{ $this->deletingChannel->id }})" variant="filled">
                            {{ __('Disable instead') }}
                        </flux:button>
                    @endif

                    <flux:button wire:click="delete({{ $this->deletingChannel->id }})" variant="danger">
                        {{ __('Delete permanently') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
