<?php

use App\Services\HealthReport;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Read-only. The only things to do from here are the refresh buttons that
 * already exist, so it links to them rather than adding any of its own.
 */
new #[Title('Health')] class extends Component
{
    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return ['checks' => app(HealthReport::class)->checks()];
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Health') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Health')" :subheading="__('Whether everything the app depends on is working.')">
        <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
            @foreach ($checks as $check)
                <li class="flex items-start gap-3 py-3" data-health="{{ $check->ok === null ? 'unknown' : ($check->ok ? 'ok' : 'not-ok') }}">
                    @if ($check->ok === true)
                        <flux:icon.check-circle variant="mini" class="mt-0.5 shrink-0 text-green-600 dark:text-green-500" />
                        <span class="sr-only">{{ __('OK') }}</span>
                    @elseif ($check->ok === false)
                        <flux:icon.exclamation-circle variant="mini" class="mt-0.5 shrink-0 text-amber-600 dark:text-amber-500" />
                        <span class="sr-only">{{ __('Not OK') }}</span>
                    @else
                        <flux:icon.minus-circle variant="mini" class="mt-0.5 shrink-0 text-zinc-400" />
                    @endif

                    <div class="min-w-0">
                        <flux:text class="font-medium text-zinc-800! dark:text-white!">{{ $check->label }}</flux:text>
                        <flux:text size="sm">{{ $check->detail }}</flux:text>

                        @if ($check->at)
                            <flux:text size="sm" class="text-zinc-400!">{{ $check->at->toDayDateTimeString() }}</flux:text>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        <flux:text size="sm" class="mt-6">
            {{ __('To refresh now, use') }}
            <flux:link :href="route('feed')" wire:navigate>{{ __('Refresh all on the feed') }}</flux:link>
            {{ __('or') }}
            <flux:link :href="route('channels.index')" wire:navigate>{{ __('a channel\'s own refresh') }}</flux:link>.
        </flux:text>
    </x-pages::settings.layout>
</section>
