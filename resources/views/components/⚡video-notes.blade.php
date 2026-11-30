<?php

use App\Models\Video;
use App\Models\VideoNote;
use App\Services\YouTube\DurationParser;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Your notes on a video, under the watch page's actions. Several per video,
 * each optionally pinned to a moment that plays from there when clicked.
 * They are yours, so they live apart from the archived metadata.
 */
new class extends Component
{
    public Video $video;

    public string $body = '';

    /** The moment the note being written is about, if any. */
    public ?int $atSeconds = null;

    public ?int $editingId = null;

    public string $editingBody = '';

    /**
     * @return Collection<int, VideoNote>
     */
    #[Computed]
    public function notes(): Collection
    {
        return $this->video->notes()->get();
    }

    /**
     * Pins the note being written to where the player is. The watch page
     * passes the time in; nothing is pinned if it could not say.
     */
    public function pinTo(?int $seconds): void
    {
        $this->atSeconds = $seconds === null || $seconds < 0 ? null : $seconds;
    }

    #[Computed]
    public function atForHumans(): ?string
    {
        return app(DurationParser::class)->toHuman($this->atSeconds);
    }

    public function unpin(): void
    {
        $this->atSeconds = null;
    }

    public function add(): void
    {
        $this->validate([
            'body' => ['required', 'string', 'max:5000'],
            'atSeconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->video->notes()->create([
            'body' => trim($this->body),
            'at_seconds' => $this->atSeconds,
        ]);

        $this->reset('body', 'atSeconds');
        unset($this->notes);
    }

    public function edit(int $noteId): void
    {
        $note = $this->note($noteId);

        $this->editingId = $note->id;
        $this->editingBody = $note->body;
        $this->resetErrorBag();
    }

    /**
     * Saves the note being edited. Emptying it is how you would expect to
     * get rid of it, so an empty note is deleted rather than refused.
     */
    public function save(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $note = $this->note($this->editingId);

        if (trim($this->editingBody) === '') {
            $note->delete();
        } else {
            $this->validate(['editingBody' => ['string', 'max:5000']]);
            $note->update(['body' => trim($this->editingBody)]);
        }

        $this->cancel();
        unset($this->notes);
    }

    public function cancel(): void
    {
        $this->reset('editingId', 'editingBody');
    }

    public function delete(int $noteId): void
    {
        $this->note($noteId)->delete();

        if ($this->editingId === $noteId) {
            $this->cancel();
        }

        unset($this->notes);
    }

    private function note(int $noteId): VideoNote
    {
        return $this->video->notes()->findOrFail($noteId);
    }
}; ?>

<div class="mt-6 border-t border-zinc-200 pt-6 dark:border-zinc-700" data-video-notes>
    <flux:heading size="sm" level="2">{{ __('Your notes') }}</flux:heading>

    @if ($this->notes->isNotEmpty())
        <ul class="mt-3 space-y-3">
            @foreach ($this->notes as $note)
                <li wire:key="note-{{ $note->id }}" class="group/note flex items-start gap-3">
                    @if ($note->at_for_humans)
                        <button
                            type="button"
                            data-calm-seek="{{ $note->at_seconds }}"
                            class="mt-0.5 shrink-0 cursor-pointer rounded bg-zinc-100 px-1.5 py-0.5 text-xs font-medium tabular-nums text-zinc-700 hover:bg-zinc-200 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700"
                            title="{{ __('Play from here') }}"
                        >{{ $note->at_for_humans }}</button>
                    @endif

                    @if ($editingId === $note->id)
                        <form wire:submit="save" class="flex-1 space-y-2">
                            <flux:textarea
                                wire:model="editingBody"
                                rows="3"
                                :aria-label="__('Edit note')"
                                x-init="$el.focus()"
                                x-on:keydown.meta.enter.prevent="$wire.save()"
                                x-on:keydown.ctrl.enter.prevent="$wire.save()"
                                x-on:keydown.escape.prevent.stop="$wire.cancel()"
                            />
                            <flux:error name="editingBody" />

                            <div class="flex gap-2">
                                <flux:button type="submit" size="xs" variant="primary">{{ __('Save') }}</flux:button>
                                <flux:button type="button" wire:click="cancel" size="xs" variant="ghost">{{ __('Cancel') }}</flux:button>
                            </div>
                        </form>
                    @else
                        <flux:text class="min-w-0 flex-1 whitespace-pre-line break-words text-zinc-800 dark:text-zinc-200">{{ $note->body }}</flux:text>

                        <div class="flex shrink-0 gap-1 opacity-0 transition-opacity group-hover/note:opacity-100 focus-within:opacity-100 touch:opacity-100">
                            <flux:button wire:click="edit({{ $note->id }})" size="xs" variant="ghost" icon="pencil-square" :aria-label="__('Edit note')" />
                            <flux:button
                                wire:click="delete({{ $note->id }})"
                                wire:confirm="{{ __('Delete this note?') }}"
                                size="xs"
                                variant="ghost"
                                icon="trash"
                                :aria-label="__('Delete note')"
                            />
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <form wire:submit="add" class="mt-3 space-y-2">
        <flux:textarea
            wire:model="body"
            rows="2"
            resize="vertical"
            :placeholder="__('What you want to remember from this one')"
            :aria-label="__('New note')"
            x-on:keydown.meta.enter.prevent="$wire.add()"
            x-on:keydown.ctrl.enter.prevent="$wire.add()"
        />
        <flux:error name="body" />

        <div class="flex flex-wrap items-center gap-2">
            <flux:button type="submit" size="sm" variant="filled">{{ __('Add note') }}</flux:button>

            @if ($atSeconds !== null)
                <span class="inline-flex items-center gap-1 rounded-full bg-zinc-100 py-0.5 pr-1 pl-2 text-xs tabular-nums text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                    {{ __('at') }} {{ $this->atForHumans }}
                    <button type="button" wire:click="unpin" class="cursor-pointer rounded-full p-0.5 hover:bg-zinc-200 dark:hover:bg-zinc-700" aria-label="{{ __('Not at a moment') }}">
                        <flux:icon.x-mark variant="micro" class="size-3" />
                    </button>
                </span>
            @else
                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    icon="clock"
                    x-on:click="$wire.pinTo(window.calmCurrentTime ? window.calmCurrentTime() : null)"
                >
                    {{ __('At the current time') }}
                </flux:button>
            @endif

            <flux:text size="sm" class="ms-auto hidden sm:block">{{ __('Ctrl+Enter to add') }}</flux:text>
        </div>
    </form>
</div>
