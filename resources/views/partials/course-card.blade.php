{{-- One course on the courses page. Courses are usually ordinary websites,
     so nothing is embedded: Continue opens the lesson you saved, or else the
     course, in a new tab. --}}
@php
    $finished = $course->isFinished();
@endphp

<article
    wire:key="course-{{ $course->id }}"
    data-reading-list-course="{{ $course->reading_list_id }}"
    @class([
        'group/course flex flex-col gap-4 rounded-2xl border p-5 transition',
        'border-zinc-200 bg-white hover:border-indigo-300 hover:shadow-sm dark:border-zinc-700 dark:bg-zinc-900 dark:hover:border-indigo-500/60' => ! $finished,
        'border-zinc-200/70 bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/50' => $finished,
    ])
>
    <div class="flex items-start gap-4">
        <x-progress-ring :percent="$course->percent_complete" :finished="$finished" class="size-14 text-sm" />

        <div class="min-w-0 flex-1">
            <flux:heading class="leading-snug">{{ $course->title }}</flux:heading>

            <flux:text size="sm" class="mt-1 tabular-nums">
                {{ $course->percent_complete }}% {{ __('done') }}
                @if ($course->duration_for_humans)
                    @if (! $finished && $course->time_left_for_humans && $course->percent_complete > 0)
                        · {{ $course->time_left_for_humans }} {{ __('left of') }} {{ $course->duration_for_humans }}
                    @else
                        · {{ $course->duration_for_humans }}
                    @endif
                @endif
            </flux:text>
        </div>
    </div>

    @if ($course->resume_note || $course->resume_url)
        <div class="flex items-start gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-900 dark:bg-indigo-500/10 dark:text-indigo-200">
            <flux:icon.bookmark variant="micro" class="mt-0.5 shrink-0" />
            <span class="min-w-0 break-words">{{ $course->resume_note ?: __('You saved the lesson you were on.') }}</span>
        </div>
    @endif

    @if ($course->notes)
        <div x-data="{ open: false, clamped: false }" class="text-sm text-zinc-600 dark:text-zinc-400">
            <div class="break-words" :class="open ? '' : 'line-clamp-3'" x-init="$nextTick(() => clamped = $el.scrollHeight > $el.clientHeight)" data-course-notes>{{ $course->notes_html }}</div>

            <button type="button" x-show="clamped" x-cloak x-on:click="open = ! open" class="mt-1 cursor-pointer text-xs font-medium text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">
                <span x-show="! open">{{ __('More') }}</span>
                <span x-show="open" x-cloak>{{ __('Less') }}</span>
            </button>
        </div>
    @endif

    <div class="mt-auto flex flex-wrap items-center gap-2 pt-1">
        @if ($course->continue_url)
            <flux:button
                :href="$course->continue_url"
                target="_blank"
                rel="noopener"
                size="sm"
                :variant="$finished ? 'subtle' : ($course->isNotStarted() ? 'filled' : 'primary')"
                icon-trailing="arrow-top-right-on-square"
            >
                {{ $finished ? __('Open course') : ($course->isNotStarted() ? __('Start') : __('Continue')) }}
            </flux:button>
        @endif

        @if ($configured)
            <flux:button wire:click="editProgress({{ $course->id }})" size="sm" variant="ghost" icon="pencil-square">
                {{ __('Update progress') }}
            </flux:button>
        @endif
    </div>
</article>
