{{--
    A percentage as a ring with the figure in the middle. Used where a bar
    would be lost: the courses page, where progress is the point.
--}}
@props(['percent' => 0, 'finished' => false])

@php
    $percent = max(0, min(100, (int) $percent));
@endphp

<div
    {{ $attributes->class('relative inline-grid shrink-0 place-items-center') }}
    role="img"
    aria-label="{{ $percent }}% {{ __('complete') }}"
>
    <svg viewBox="0 0 36 36" class="size-full -rotate-90" aria-hidden="true">
        <circle cx="18" cy="18" r="15.5" fill="none" stroke-width="3.5" class="stroke-zinc-200 dark:stroke-zinc-700" />

        @if ($percent > 0)
            <circle
                cx="18"
                cy="18"
                r="15.5"
                fill="none"
                stroke-width="3.5"
                stroke-linecap="round"
                pathLength="100"
                stroke-dasharray="{{ $percent }} 100"
                @class([
                    'transition-[stroke-dasharray] duration-700',
                    'stroke-emerald-500' => $finished,
                    'stroke-indigo-500 dark:stroke-indigo-400' => ! $finished,
                ])
            />
        @endif
    </svg>

    <span class="absolute inset-0 grid place-items-center font-semibold tabular-nums text-zinc-800 dark:text-zinc-100">
        @if ($finished)
            <flux:icon.check class="size-1/3 text-emerald-500" />
        @else
            <span>{{ $percent }}<span class="text-[0.7em] font-medium text-zinc-500 dark:text-zinc-400">%</span></span>
        @endif
    </span>
</div>
