<?php

use App\Exceptions\ReadingListException;
use App\Livewire\ReadingListPage;
use App\Models\ReadingListCourse;
use App\Services\ReadingList\ReadingListSync;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

new #[Title('Courses')] class extends ReadingListPage
{
    public ?int $editingCourseId = null;

    public bool $progressOpen = false;

    /** 0 to 99: Personal Assistant completes an item itself. */
    public int $percent = 0;

    public string $resumeUrl = '';

    public string $resumeNote = '';

    /** Personal Assistant turning down a progress update, kept apart from a failed refresh. */
    public ?string $progressError = null;

    public function editProgress(int $courseId): void
    {
        $course = ReadingListCourse::findOrFail($courseId);

        $this->editingCourseId = $course->id;
        $this->percent = min(99, $course->percent_complete);
        $this->resumeUrl = $course->resume_url ?? '';
        $this->resumeNote = $course->resume_note ?? '';
        $this->resetErrorBag();
        $this->progressOpen = true;
    }

    /**
     * Keeps where you are up to here and sends the percentage to Personal
     * Assistant. The bookmark is Calm Tube's own, so it is saved even when
     * Personal Assistant does not take the percentage.
     */
    public function saveProgress(ReadingListSync $sync): void
    {
        $course = ReadingListCourse::findOrFail($this->editingCourseId);

        $this->validate([
            'percent' => ['required', 'integer', 'min:0', 'max:99'],
            'resumeUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'resumeNote' => ['nullable', 'string', 'max:255'],
        ]);

        $course->forceFill([
            'resume_url' => trim($this->resumeUrl) === '' ? null : trim($this->resumeUrl),
            'resume_note' => trim($this->resumeNote) === '' ? null : trim($this->resumeNote),
        ])->save();

        $this->progressOpen = false;
        $this->status = null;
        $this->progressError = null;

        if ($this->percent === $course->percent_complete) {
            $course->forceFill(['progress_recorded_at' => now()])->save();
            $this->status = __('Saved where you are up to in :title.', ['title' => $course->title]);

            return;
        }

        try {
            $sync->recordCourseProgress($course, $this->percent);
        } catch (ReadingListException $exception) {
            $this->progressError = __('Saved where you are up to, but Personal Assistant did not take the progress.').' '.$exception->getMessage();

            return;
        }

        $this->status = $course->isFinished()
            ? __(':title is finished. Well done.', ['title' => $course->title])
            : __(':title is now :percent% done.', ['title' => $course->title, 'percent' => $course->percent_complete]);
    }

    #[Computed]
    public function editingCourse(): ?ReadingListCourse
    {
        return $this->editingCourseId === null ? null : ReadingListCourse::find($this->editingCourseId);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $sync = app(ReadingListSync::class);
        [$finished, $open] = $this->courses()->partition(fn (ReadingListCourse $course): bool => $course->isFinished());
        [$inProgress, $upNext] = $open->partition(fn (ReadingListCourse $course): bool => $course->isInProgress());

        // The one to pick up: the course you last moved on, or with nothing
        // started, the first one waiting.
        $current = $inProgress->first() ?? $upNext->first();

        return [
            'current' => $current,
            'inProgress' => $inProgress->reject(fn (ReadingListCourse $course): bool => $course->is($current))->values(),
            'upNext' => $upNext->reject(fn (ReadingListCourse $course): bool => $course->is($current))->values(),
            'finished' => $finished->values(),
            'startedCount' => $inProgress->count(),
            'minutesLeft' => (int) $inProgress->sum(fn (ReadingListCourse $course): int => (int) $course->minutes_left),
            'configured' => $sync->isConfigured(),
            'lastRefreshedAt' => $sync->lastRefreshedAt(),
            'stale' => $sync->isConfigured() && $sync->isStale(),
        ];
    }

    /**
     * Whatever you have started first, the one you last recorded progress on
     * leading, then Personal Assistant's priority (important × urgent), then
     * the list's own order.
     *
     * @return Collection<int, ReadingListCourse>
     */
    private function courses(): Collection
    {
        return ReadingListCourse::query()
            ->orderBy('position')
            ->get()
            ->sortBy([
                fn (ReadingListCourse $a, ReadingListCourse $b): int => $b->isInProgress() <=> $a->isInProgress(),
                fn (ReadingListCourse $a, ReadingListCourse $b): int => $b->progress_recorded_at?->getTimestamp() <=> $a->progress_recorded_at?->getTimestamp(),
                fn (ReadingListCourse $a, ReadingListCourse $b): int => $b->priority <=> $a->priority,
                fn (ReadingListCourse $a, ReadingListCourse $b): int => $a->position <=> $b->position,
            ])
            ->values();
    }
}; ?>

<section class="w-full" @if ($stale) wire:init="autoRefresh" @endif>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Courses') }}</flux:heading>

            <flux:text class="mt-1">
                {{ __('The courses on your reading list, for when you have time to spare.') }}
            </flux:text>
        </div>

        @if ($configured)
            <div class="flex flex-wrap items-center gap-3">
                @if ($lastRefreshedAt)
                    <flux:text size="sm" wire:loading.remove wire:target="refresh, autoRefresh">
                        {{ __('Last updated') }} {{ $lastRefreshedAt->diffForHumans() }}@if ($error) ({{ __("couldn't reach Personal Assistant") }})@endif
                    </flux:text>
                @endif

                <flux:text size="sm" wire:loading wire:target="refresh, autoRefresh">
                    {{ __('Checking your reading list') }}…
                </flux:text>

                <flux:button
                    wire:click="refresh"
                    icon="arrow-path"
                    variant="subtle"
                    wire:loading.attr="disabled"
                    class="data-loading:opacity-50"
                >
                    {{ __('Refresh') }}
                </flux:button>
            </div>
        @endif
    </div>

    @if ($status)
        <flux:callout variant="success" icon="check-circle" class="mt-4">
            {{ $status }}

            <x-slot name="controls">
                <flux:button
                    wire:click="dismissStatus"
                    size="xs"
                    variant="subtle"
                    icon="x-mark"
                    title="{{ __('Close') }}"
                    aria-label="{{ __('Close') }}"
                />
            </x-slot>
        </flux:callout>
    @endif

    @if ($progressError)
        <flux:callout variant="warning" class="mt-4">{{ $progressError }}</flux:callout>
    @endif

    {{-- With a copy to show, the line beside Refresh already says so. --}}
    @if ($error && ! $lastRefreshedAt)
        <flux:callout variant="warning" class="mt-4">{{ $error }}</flux:callout>
    @endif

    @unless ($configured)
        <flux:callout variant="warning" class="mt-4">
            {{ __('Personal Assistant is not set up. Add READING_LIST_URL, READING_LIST_IDENTIFIER and READING_LIST_TOKEN to your .env.') }}
        </flux:callout>
    @endunless

    @if (! $current && $finished->isEmpty())
        <div class="mt-16 text-center">
            <flux:heading size="lg">{{ __('No courses in your reading list.') }}</flux:heading>

            <flux:text class="mt-2">
                {{ __('Reading list items in the Course category in Personal Assistant show up here.') }}
            </flux:text>
        </div>
    @else
        @if ($current)
            {{-- The one course to pick up, given the room to make it inviting. --}}
            <div
                class="relative mt-6 overflow-hidden rounded-3xl border border-indigo-100 bg-gradient-to-br from-indigo-50 via-white to-emerald-50 p-6 sm:p-8 dark:border-indigo-500/20 dark:from-indigo-950/60 dark:via-zinc-900 dark:to-emerald-950/40"
                wire:key="course-current-{{ $current->id }}"
                data-reading-list-course="{{ $current->reading_list_id }}"
                data-current-course
            >
                <div aria-hidden="true" class="pointer-events-none absolute -top-24 -right-24 size-72 rounded-full bg-indigo-200/40 blur-3xl dark:bg-indigo-500/10"></div>

                <div class="relative flex flex-col gap-6 sm:flex-row sm:items-center">
                    <x-progress-ring :percent="$current->percent_complete" class="size-28 text-2xl sm:size-36 sm:text-3xl" />

                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-semibold tracking-wider text-indigo-600 uppercase dark:text-indigo-300">
                            {{ $current->isInProgress() ? __('Pick up where you left off') : __('Ready when you are') }}
                        </p>

                        <flux:heading size="xl" level="2" class="mt-2 leading-tight">{{ $current->title }}</flux:heading>

                        <flux:text class="mt-2 tabular-nums">
                            {{ $current->percent_complete }}% {{ __('done') }}
                            @if ($current->time_left_for_humans && $current->isInProgress())
                                · {{ __('about') }} {{ $current->time_left_for_humans }} {{ __('left of') }} {{ $current->duration_for_humans }}
                            @elseif ($current->duration_for_humans)
                                · {{ $current->duration_for_humans }}
                            @endif
                            @if ($current->progress_recorded_at)
                                · {{ __('last moved on') }} {{ $current->progress_recorded_at->diffForHumans() }}
                            @endif
                        </flux:text>

                        @if ($current->resume_note || $current->resume_url)
                            <div class="mt-4 inline-flex max-w-full items-start gap-2 rounded-xl bg-white/80 px-3 py-2 text-sm text-zinc-700 shadow-xs ring-1 ring-indigo-100 dark:bg-zinc-800/80 dark:text-zinc-200 dark:ring-indigo-500/20">
                                <flux:icon.bookmark variant="micro" class="mt-0.5 shrink-0 text-indigo-500" />
                                <span class="min-w-0 break-words">{{ $current->resume_note ?: __('You saved the lesson you were on.') }}</span>
                            </div>
                        @endif

                        @if ($current->notes)
                            <div x-data="{ open: false, clamped: false }" class="mt-4 max-w-prose text-sm text-zinc-600 dark:text-zinc-400">
                                <div class="break-words" :class="open ? '' : 'line-clamp-2'" x-init="$nextTick(() => clamped = $el.scrollHeight > $el.clientHeight)" data-course-notes>{{ $current->notes_html }}</div>

                                <button type="button" x-show="clamped" x-cloak x-on:click="open = ! open" class="mt-1 cursor-pointer text-xs font-medium text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">
                                    <span x-show="! open">{{ __('More') }}</span>
                                    <span x-show="open" x-cloak>{{ __('Less') }}</span>
                                </button>
                            </div>
                        @endif

                        <div class="mt-6 flex flex-wrap items-center gap-3">
                            @if ($current->continue_url)
                                <flux:button
                                    :href="$current->continue_url"
                                    target="_blank"
                                    rel="noopener"
                                    variant="primary"
                                    icon-trailing="arrow-top-right-on-square"
                                >
                                    {{ $current->isNotStarted() ? __('Start the course') : __('Continue') }}
                                </flux:button>
                            @endif

                            @if ($configured)
                                <flux:button wire:click="editProgress({{ $current->id }})" variant="subtle" icon="pencil-square">
                                    {{ __('Update progress') }}
                                </flux:button>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            @if ($startedCount > 1 || $minutesLeft > 0 || $finished->isNotEmpty())
                <flux:text size="sm" class="mt-3 tabular-nums" data-course-summary>
                    {{ trans_choice(':count course on the go|:count courses on the go', $startedCount) }}
                    @if ($minutesLeft > 0)
                        · {{ __('about') }} {{ ReadingListCourse::formatMinutes($minutesLeft) }} {{ __('left across them') }}
                    @endif
                    @if ($finished->isNotEmpty())
                        · {{ trans_choice(':count finished|:count finished', $finished->count()) }}
                    @endif
                </flux:text>
            @endif
        @endif

        @if ($inProgress->isNotEmpty())
            <flux:heading size="lg" level="2" class="mt-10">{{ __('Also on the go') }}</flux:heading>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($inProgress as $course)
                    @include('partials.course-card', ['course' => $course])
                @endforeach
            </div>
        @endif

        @if ($upNext->isNotEmpty())
            <flux:heading size="lg" level="2" class="mt-10">{{ __('Up next') }}</flux:heading>

            <flux:text size="sm" class="mt-1">{{ __('In the order Personal Assistant gives them priority.') }}</flux:text>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($upNext as $course)
                    @include('partials.course-card', ['course' => $course])
                @endforeach
            </div>
        @endif

        @if ($finished->isNotEmpty())
            <details class="group mt-10" data-finished-courses>
                <summary class="flex cursor-pointer list-none items-center gap-2 select-none">
                    <flux:icon.chevron-right variant="micro" class="text-zinc-400 transition-transform group-open:rotate-90" />
                    <flux:heading>{{ __('Finished') }}</flux:heading>
                    <flux:badge size="sm" color="green">{{ $finished->count() }}</flux:badge>
                </summary>

                <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($finished as $course)
                        @include('partials.course-card', ['course' => $course])
                    @endforeach
                </div>
            </details>
        @endif
    @endif

    <flux:modal wire:model.self="progressOpen" class="w-full max-w-md">
        @if ($this->editingCourse)
            <form wire:submit="saveProgress" class="space-y-6" x-data="{ percent: $wire.entangle('percent') }">
                <div>
                    <flux:heading size="lg">{{ __('Where are you up to?') }}</flux:heading>

                    <flux:text class="mt-1">{{ $this->editingCourse->title }}</flux:text>
                </div>

                <div class="flex items-center gap-5">
                    <div class="relative grid size-20 shrink-0 place-items-center">
                        <svg viewBox="0 0 36 36" class="size-full -rotate-90" aria-hidden="true">
                            <circle cx="18" cy="18" r="15.5" fill="none" stroke-width="3.5" class="stroke-zinc-200 dark:stroke-zinc-700" />
                            <circle cx="18" cy="18" r="15.5" fill="none" stroke-width="3.5" stroke-linecap="round" pathLength="100" :stroke-dasharray="`${percent} 100`" class="stroke-indigo-500 transition-[stroke-dasharray] dark:stroke-indigo-400" />
                        </svg>
                        <span class="absolute text-lg font-semibold tabular-nums" x-text="`${percent}%`"></span>
                    </div>

                    <div class="flex-1">
                        <label for="course-percent" class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('Progress') }}</label>
                        <input
                            id="course-percent"
                            type="range"
                            min="0"
                            max="99"
                            step="1"
                            x-model.number="percent"
                            class="mt-2 w-full cursor-pointer accent-indigo-500"
                        />

                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ([25, 50, 75] as $mark)
                                <button type="button" x-on:click="percent = {{ $mark }}" class="cursor-pointer rounded-full border border-zinc-200 px-2.5 py-0.5 text-xs tabular-nums hover:border-indigo-400 dark:border-zinc-700">{{ $mark }}%</button>
                            @endforeach

                            <button type="button" x-on:click="percent = {{ (int) config('calm-tube.reading_list.done_percent') }}" class="cursor-pointer rounded-full border border-emerald-300 px-2.5 py-0.5 text-xs text-emerald-700 hover:bg-emerald-50 dark:border-emerald-700 dark:text-emerald-300 dark:hover:bg-emerald-950">{{ __('Finished') }}</button>
                        </div>
                    </div>
                </div>

                <flux:error name="percent" />

                <flux:input
                    wire:model="resumeNote"
                    :label="__('Where you are up to')"
                    :placeholder="__('Module 4, lesson 2: migrations')"
                    :description="__('Shown on the course so you know where to start next time.')"
                />

                <flux:input
                    wire:model="resumeUrl"
                    type="url"
                    :label="__('Link to that lesson')"
                    placeholder="https://"
                    :description="__('Continue opens this instead of the course’s front page. Leave it empty to open the course.')"
                />

                <flux:text size="sm">
                    {{ __('The percentage is sent to Personal Assistant, which finishes the item itself. Where you are up to stays here.') }}
                </flux:text>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
