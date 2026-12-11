<?php

use App\Enums\SamplePeriod;
use App\Models\Channel;
use App\Models\ChannelGroup;
use Illuminate\Database\Eloquent\Collection;
use App\Services\ChannelMuter;
use App\Services\ChannelSampler;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The per-channel settings modal, opened from anywhere with an edit-channel
 * event: the channel list's menu, or right-clicking a channel on a card.
 *
 * One instance per page rather than one per card, so a grid of videos does
 * not carry a grid of hidden forms.
 */
new class extends Component
{
    public ?int $editingId = null;

    public bool $editOpen = false;

    public string $customName = '';

    public string $playbackRate = '';

    /** Seconds of sponsor plug at the end of every video; empty means none. */
    public string $outroSeconds = '';

    /** Uploads a day or week to keep from this channel; empty means all of them. */
    public string $sampleLimit = '';

    /** day | week */
    public string $samplePeriod = 'day';

    /** What you want from the channel, for the weekly pick to judge against. */
    public string $sampleNote = '';

    /** A channel group id, "new" to name one, or empty for none. */
    public string $groupId = '';

    public string $newGroupName = '';

    /** Words or phrases never wanted from this channel, one a line. */
    public string $mutedWords = '';

    /** Ask the AI model for a short summary of each video's description. Off unless chosen. */
    public bool $summarizeDescriptions = false;

    /** Send every new video straight to the Saved tab. Off unless chosen. */
    public bool $saveNewVideosForLater = false;

    #[On('edit-channel')]
    public function edit(int $channelId): void
    {
        $channel = Channel::findOrFail($channelId);

        $this->editingId = $channel->id;
        $this->customName = $channel->custom_name ?? '';
        $this->playbackRate = $channel->playback_rate === null ? '' : (string) $channel->playback_rate;
        $this->outroSeconds = $channel->outro_seconds === null ? '' : (string) $channel->outro_seconds;
        $this->sampleLimit = $channel->sample_limit === null ? '' : (string) $channel->sample_limit;
        $this->samplePeriod = $channel->sample_period->value;
        $this->sampleNote = $channel->sample_note ?? '';
        $this->groupId = $channel->channel_group_id === null ? '' : (string) $channel->channel_group_id;
        $this->newGroupName = '';
        $this->mutedWords = implode("\n", $channel->mutedWords());
        $this->summarizeDescriptions = $channel->summarizes_descriptions;
        $this->saveNewVideosForLater = $channel->saves_new_videos_for_later;
        $this->resetErrorBag();
        $this->editOpen = true;
    }

    public function save(ChannelSampler $sampler, ChannelMuter $muter): void
    {
        $channel = Channel::findOrFail($this->editingId);

        /** @var list<float> $rates */
        $rates = config('calm-tube.player.playback_rates');

        $this->validate([
            'customName' => ['nullable', 'string', 'max:255'],
            'playbackRate' => [
                'nullable',
                Rule::in(array_map(fn (float $rate): string => (string) $rate, $rates)),
            ],
            'outroSeconds' => ['nullable', 'integer', 'min:1', 'max:120'],
            'sampleLimit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'samplePeriod' => ['required', Rule::enum(SamplePeriod::class)],
            'sampleNote' => ['nullable', 'string', 'max:2000'],
            'groupId' => ['nullable', Rule::in(['new', ...ChannelGroup::query()->pluck('id')->map(fn (int $id): string => (string) $id)])],
            'newGroupName' => ['exclude_unless:groupId,new', 'required', 'string', 'max:64'],
            'mutedWords' => ['nullable', 'string', 'max:2000'],
            'summarizeDescriptions' => ['boolean'],
            'saveNewVideosForLater' => ['boolean'],
        ]);

        $words = array_values(array_unique(array_filter(
            array_map(fn (string $line): string => trim($line), preg_split('/\R/u', $this->mutedWords) ?: []),
            fn (string $word): bool => $word !== '',
        )));

        $groupId = match ($this->groupId) {
            '' => null,
            'new' => ChannelGroup::query()->firstOrCreate(['name' => trim($this->newGroupName)])->id,
            default => (int) $this->groupId,
        };

        // An emptied field means "go back to what YouTube calls it", not an
        // empty name, so it is stored as null rather than ''.
        $channel->forceFill([
            'custom_name' => $this->customName === '' ? null : $this->customName,
            'playback_rate' => $this->playbackRate === '' ? null : (float) $this->playbackRate,
            'outro_seconds' => $this->outroSeconds === '' ? null : (int) $this->outroSeconds,
            'sample_limit' => $this->sampleLimit === '' ? null : (int) $this->sampleLimit,
            'sample_period' => SamplePeriod::from($this->samplePeriod),
            'sample_note' => trim($this->sampleNote) === '' ? null : trim($this->sampleNote),
            'channel_group_id' => $groupId,
            'muted_words' => $words === [] ? null : $words,
            'summarizes_descriptions' => $this->summarizeDescriptions,
            'saves_new_videos_for_later' => $this->saveNewVideosForLater,
        ])->save();

        // A group nobody is in any more is gone, so the feed's filter never
        // offers an empty one.
        ChannelGroup::query()->whereDoesntHave('channels')->delete();

        // Applied to what is already here, not only to the next refresh:
        // setting a limit and seeing the feed unchanged would read as broken.
        // Muted words first, so the limit counts only what is left.
        $muted = $muter->apply($channel->fresh());
        $setAside = $sampler->apply($channel->fresh());

        $this->editOpen = false;
        $this->editingId = null;

        // Whichever page opened this re-renders with the new settings.
        $this->dispatch('channel-saved');

        $said = array_filter([
            $channel->isSampled() && $setAside > 0 ? "{$setAside} videos set aside." : null,
            $muted > 0 ? trans_choice(':count video muted.|:count videos muted.', $muted) : null,
        ]);

        Flux::toast(text: trim("Saved {$channel->display_name}. ".implode(' ', $said)));
    }

    /**
     * @return Collection<int, ChannelGroup>
     */
    #[Computed]
    public function groups(): Collection
    {
        return ChannelGroup::query()->orderBy('name')->get();
    }

    #[Computed]
    public function editingChannel(): ?Channel
    {
        return $this->editingId === null ? null : Channel::find($this->editingId);
    }
}; ?>

<div>
    <flux:modal wire:model.self="editOpen" class="w-full max-w-md">
        @if ($this->editingChannel)
            <form wire:submit="save" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Edit') }} {{ $this->editingChannel->title }}</flux:heading>

                    <flux:text class="mt-1">
                        {{ __('Only how it appears here. Nothing is sent to YouTube.') }}
                    </flux:text>
                </div>

                <flux:input
                    wire:model="customName"
                    :label="__('Your name for it')"
                    :placeholder="$this->editingChannel->title"
                    :description="__('Leave it empty to use the name YouTube gives it.')"
                />

                <flux:select
                    wire:model.live="groupId"
                    :label="__('Group')"
                    :description="__('Name a few groups to narrow the feed to one of them. A channel is in one group at most.')"
                >
                    <flux:select.option value="">{{ __('No group') }}</flux:select.option>

                    @foreach ($this->groups as $group)
                        <flux:select.option value="{{ $group->id }}">{{ $group->name }}</flux:select.option>
                    @endforeach

                    <flux:select.option value="new">{{ __('A new group…') }}</flux:select.option>
                </flux:select>

                @if ($groupId === 'new')
                    <flux:input wire:model="newGroupName" :label="__('New group')" :placeholder="__('Learning')" />
                @endif

                <flux:select wire:model="playbackRate" :label="__('Playback speed')">
                    <flux:select.option value="">{{ __('Normal speed') }}</flux:select.option>

                    @foreach (config('calm-tube.player.playback_rates') as $rate)
                        @continue ($rate === 1.0)

                        <flux:select.option value="{{ $rate }}">{{ $rate }}×</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input
                    wire:model="outroSeconds"
                    type="number"
                    min="1"
                    max="120"
                    :label="__('Finish early (seconds)')"
                    placeholder="15"
                    :description="__('For channels that end every video with the same sponsor plug. The video counts as finished this many seconds before the end, and you are sent back to your list. Leave it empty to watch to the end.')"
                />

                <flux:select
                    wire:model.live="sampleLimit"
                    :label="__('How much of this channel reaches your feed')"
                    :description="__('For channels that publish far more than you want to watch. The rest stay on the channel page. Nothing is deleted.')"
                >
                    <flux:select.option value="">{{ __('Everything it publishes') }}</flux:select.option>

                    @foreach ([1, 2, 3, 5, 10] as $limit)
                        <flux:select.option value="{{ $limit }}">{{ $limit }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($sampleLimit !== '')
                    <flux:radio.group wire:model.live="samplePeriod" :label="__('Counted')">
                        <flux:radio
                            value="day"
                            :label="__('A day, keeping the longest')"
                            :description="__('For channels that publish one real video and a pile of clips cut from it.')"
                        />
                        <flux:radio
                            value="week"
                            :label="__('A week, picked for you')"
                            :description="__('Uploads wait until the week is over, then a local AI model picks the ones most worth your time. It can pick fewer, or none.')"
                        />
                    </flux:radio.group>

                    @if ($samplePeriod === 'week')
                        <flux:textarea
                            wire:model="sampleNote"
                            rows="3"
                            :label="__('What you want from this channel')"
                            :placeholder="__('Long-form teaching on hiring, offers and pricing. Skip motivational one-liners.')"
                            :description="__('The pick also learns from what you finish, abandon and hide here.')"
                        />
                    @endif
                @endif

                <flux:textarea
                    wire:model="mutedWords"
                    rows="3"
                    :label="__('Muted words')"
                    :placeholder="__('reacts').PHP_EOL.__('podcast clip')"
                    :description="__('One word or phrase a line. A video with any of them in its title, in any case, stays on the channel page under Muted and out of your feed. Never one you have watched or started.')"
                />

                <flux:checkbox
                    wire:model="summarizeDescriptions"
                    :label="__('Summarize descriptions')"
                    :description="__('Two plain sentences on what each video covers, above its description on the watch page, written once by the AI model when you first open it. Off unless you switch it on: in production each summary is a paid call.')"
                />

                <flux:checkbox
                    wire:model="saveNewVideosForLater"
                    :label="__('Save new videos for later')"
                    :description="__('Each new video from this channel goes straight onto the Saved tab instead of Unwatched. Only videos found from now on: what is already here stays where it is.')"
                />

                @error('sampleLimit')
                    <flux:text class="text-red-600 dark:text-red-400">{{ $message }}</flux:text>
                @enderror

                <div class="flex justify-end gap-2">
                    <flux:button wire:click="$set('editOpen', false)" variant="subtle">
                        {{ __('Cancel') }}
                    </flux:button>

                    <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
