<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\ChannelDigest;
use App\Services\ReadingList\ReadingListSync;
use App\Services\YouTube\DataApiClient;
use App\Services\YouTube\ShortsCanary;
use App\Support\HealthCheck;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Number;

/**
 * Answers "is it working?" in one place. Every dependency degrades quietly
 * by design, which is right for the feed and wrong for knowing whether
 * anything has stopped. Read-only: it reports what the app already records.
 */
class HealthReport
{
    public function __construct(
        private readonly DataApiClient $api,
        private readonly ReadingListSync $readingList,
        private readonly ShortsCanary $canary,
    ) {}

    /**
     * @return list<HealthCheck>
     */
    public function checks(): array
    {
        return [
            $this->refreshes(),
            $this->channels(),
            $this->feed(),
            $this->apiKey(),
            $this->quota(),
            $this->shortsCanary(),
            $this->ai(),
            $this->weeklyPick(),
            $this->readingList(),
            $this->backup(),
        ];
    }

    private function refreshes(): HealthCheck
    {
        $last = $this->moment(Channel::query()->enabled()->max('last_refreshed_at'));

        if (! $last instanceof CarbonImmutable) {
            return new HealthCheck(__('Refreshes'), false, __('No channel has refreshed successfully yet.'));
        }

        return new HealthCheck(
            __('Refreshes'),
            ! $this->isStale($last),
            __('Last successful refresh :ago.', ['ago' => $last->diffForHumans()]),
            $last,
        );
    }

    private function channels(): HealthCheck
    {
        $channels = Channel::query()->enabled()->orderBy('title')->get();
        $staleBefore = now()->subHours((int) config('calm-tube.health.stale_after_hours'));

        $failing = $channels->filter(fn (Channel $channel): bool => $channel->last_refresh_error !== null);
        $stale = $channels->filter(fn (Channel $channel): bool => $channel->last_refresh_error === null
            && ($channel->last_refreshed_at === null || $channel->last_refreshed_at->lessThan($staleBefore)));

        if ($failing->isEmpty() && $stale->isEmpty()) {
            return new HealthCheck(__('Channels'), true, trans_choice(
                'The :count enabled channel refreshed without errors.|All :count enabled channels refreshed without errors.',
                $channels->count(),
                ['count' => $channels->count()],
            ));
        }

        $parts = [];

        if ($failing->isNotEmpty()) {
            $parts[] = __('Failing: :names.', ['names' => $failing->map(fn (Channel $channel): string => $channel->display_name)->join(', ')]);
        }

        if ($stale->isNotEmpty()) {
            $parts[] = __('Not refreshed for over :hours hours: :names.', [
                'hours' => config('calm-tube.health.stale_after_hours'),
                'names' => $stale->map(fn (Channel $channel): string => $channel->display_name)->join(', '),
            ]);
        }

        return new HealthCheck(__('Channels'), false, implode(' ', $parts));
    }

    private function feed(): HealthCheck
    {
        $answered = $this->moment(Cache::get(ChannelRefresher::FEED_ANSWERED_AT_KEY));
        $fellBack = $this->moment(Cache::get(ChannelRefresher::UPLOADS_USED_AT_KEY));

        if (! config('calm-tube.refresh.try_feed')) {
            return new HealthCheck(__('RSS feed'), null, __('Turned off: every refresh uses the uploads playlist.'), $fellBack);
        }

        if (! $answered instanceof CarbonImmutable && ! $fellBack instanceof CarbonImmutable) {
            return new HealthCheck(__('RSS feed'), null, __('Not used since this was first recorded.'));
        }

        if ($fellBack instanceof CarbonImmutable && (! $answered instanceof CarbonImmutable || $fellBack->greaterThan($answered))) {
            return new HealthCheck(
                __('RSS feed'),
                false,
                __('The last refresh fell back to the uploads playlist.').($answered instanceof CarbonImmutable
                    ? ' '.__('The feed last answered :ago.', ['ago' => $answered->diffForHumans()])
                    : ''),
                $fellBack,
            );
        }

        return new HealthCheck(__('RSS feed'), true, __('The last refresh used the feed.'), $answered);
    }

    private function apiKey(): HealthCheck
    {
        return $this->api->isConfigured()
            ? new HealthCheck(__('API key'), true, __('Set.'))
            : new HealthCheck(__('API key'), false, __('Not set: no durations, no Shorts filtering by length, and no fallback when the feed is down.'));
    }

    private function quota(): HealthCheck
    {
        $used = $this->api->unitsUsedToday();
        $limit = $this->api->dailyLimit();

        return new HealthCheck(
            __('Quota today'),
            $used < $limit,
            __(':used of :limit units used since midnight Pacific time.', [
                'used' => Number::format($used),
                'limit' => Number::format($limit),
            ]),
        );
    }

    private function shortsCanary(): HealthCheck
    {
        if (! $this->canary->isEnabled()) {
            return new HealthCheck(__('Shorts detection'), null, __('The canary check is turned off.'));
        }

        $checked = $this->canary->lastCheckedAt();
        $failure = $this->canary->failure();

        if ($failure !== null) {
            return new HealthCheck(__('Shorts detection'), false, __('The probe got a known video wrong: :what.', ['what' => $failure]), $checked);
        }

        if (! $checked instanceof CarbonImmutable) {
            return new HealthCheck(__('Shorts detection'), null, __('No canary check yet: it runs on the next refresh, once there is a known video to ask about.'));
        }

        return new HealthCheck(__('Shorts detection'), true, __('The probe answered both known videos correctly :ago.', ['ago' => $checked->diffForHumans()]), $checked);
    }

    private function ai(): HealthCheck
    {
        return new HealthCheck(
            __('AI'),
            null,
            __(':provider, model :model.', [
                'provider' => config('calm-tube.ai.provider') === 'openrouter' ? 'OpenRouter' : 'Ollama',
                'model' => config('calm-tube.ai.model'),
            ]),
        );
    }

    /**
     * Weeks that fitted the channel's budget needed no pick, so they say
     * nothing about whether the model answers.
     */
    private function weeklyPick(): HealthCheck
    {
        $digest = ChannelDigest::query()
            ->whereIn('method', [ChannelDigest::METHOD_AI, ChannelDigest::METHOD_LENGTH])
            ->latest()
            ->first();

        if ($digest === null) {
            return new HealthCheck(__('Weekly pick'), null, __('No week has been picked yet.'));
        }

        $at = $this->moment($digest->created_at);

        return $digest->method === ChannelDigest::METHOD_AI
            ? new HealthCheck(__('Weekly pick'), true, __('The model made the last pick.'), $at)
            : new HealthCheck(__('Weekly pick'), false, __('The model did not answer, so the last week was settled by length.'), $at);
    }

    private function readingList(): HealthCheck
    {
        if (! $this->readingList->isConfigured()) {
            return new HealthCheck(__('Reading list'), null, __('Not configured.'));
        }

        $last = $this->readingList->lastRefreshedAt();

        if (! $last instanceof CarbonImmutable) {
            return new HealthCheck(__('Reading list'), false, __('Never synced.'));
        }

        return new HealthCheck(
            __('Reading list'),
            ! $this->readingList->isStale(),
            __('Last synced :ago.', ['ago' => $last->diffForHumans()]),
            $last,
        );
    }

    private function backup(): HealthCheck
    {
        return new HealthCheck(__('Backup'), null, __('Not recorded.'));
    }

    private function isStale(CarbonImmutable $moment): bool
    {
        return $moment->lessThan(now()->subHours((int) config('calm-tube.health.stale_after_hours')));
    }

    private function moment(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        return is_string($value) && $value !== '' ? CarbonImmutable::instance(Date::parse($value)) : null;
    }
}
