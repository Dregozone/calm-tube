<?php

namespace App\Services;

use App\Enums\RefreshStatus;
use App\Models\Channel;
use App\Models\ChannelDigest;
use App\Models\RefreshRun;
use App\Services\YouTube\DataApiClient;
use App\Services\YouTube\ShortsCanary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as Channels;
use Illuminate\Support\Collection;

/**
 * What is wrong right now, as a line each for the top of the feed.
 *
 * Every dependency degrades quietly by design, so nothing ever stops the feed
 * working. That is right for the feed and wrong for noticing a problem, which
 * is what this is for. Each line shows only while it is true, and nothing
 * here is ever a badge, a count or a dot anywhere else.
 *
 * Read-only and a fixed handful of queries, whatever the number of channels.
 */
class FeedProblems
{
    public function __construct(
        private readonly DataApiClient $api,
        private readonly ShortsCanary $canary,
    ) {}

    /**
     * @param  Channels<int, Channel>  $channels  the enabled channels, already loaded
     * @return list<array{text: string, link: string|null, href: string|null}>
     */
    public function lines(Channels $channels): array
    {
        $lines = [];

        if (! $this->api->isConfigured()) {
            $lines[] = $this->line(__('No YouTube API key set, so durations are unavailable. Add YOUTUBE_API_KEY to your .env.'));
        }

        $struggling = $this->strugglingChannels($channels);

        if ($struggling->isNotEmpty()) {
            $lines[] = $this->line(
                trans_choice(
                    ':names is not refreshing.|:names are not refreshing.',
                    $struggling->count(),
                    ['names' => $struggling->map(fn (Channel $channel): string => $channel->display_name)->join(', ', ' and ')],
                ),
                __('See your channels.'),
                route('channels.index'),
            );
        }

        if ($this->canary->failure() !== null) {
            $lines[] = $this->line(__('Shorts detection may have stopped working: :what. Shorts could reach your feed until it is fixed.', [
                'what' => $this->canary->failure(),
            ]));
        }

        if ($this->api->isConfigured() && $this->api->isQuotaExhaustedToday()) {
            $lines[] = $this->line(__('Today’s YouTube API quota is used up, so new videos have no durations until it resets at midnight Pacific time.'));
        }

        $settledByLength = $this->settledByLength($channels);

        if ($settledByLength->isNotEmpty()) {
            $lines[] = $this->line(trans_choice(
                'The model did not answer, so last week from :names was picked by length.|The model did not answer, so last week from :names was picked by length.',
                $settledByLength->count(),
                ['names' => $settledByLength->join(', ', ' and ')],
            ));
        }

        return $lines;
    }

    /**
     * Enabled channels whose last few refreshes all failed, or which have not
     * refreshed successfully for days. A channel added in the last few days
     * has had no time to do either.
     *
     * @param  Channels<int, Channel>  $channels
     * @return Channels<int, Channel>
     */
    private function strugglingChannels(Channels $channels): Channels
    {
        if ($channels->isEmpty()) {
            return new Channels;
        }

        $failuresInARow = max((int) config('calm-tube.health.failed_refreshes'), 1);
        $staleBefore = now()->subDays(max((int) config('calm-tube.health.channel_stale_days'), 1));

        // Failed runs since each channel's last success, in one query.
        /** @var array<int, int> $failedSinceSuccess */
        $failedSinceSuccess = RefreshRun::query()
            ->join('channels', 'channels.id', '=', 'refresh_runs.channel_id')
            ->whereIn('refresh_runs.channel_id', $channels->modelKeys())
            ->where('refresh_runs.status', RefreshStatus::Failed)
            ->where(fn ($query) => $query
                ->whereNull('channels.last_refreshed_at')
                ->orWhereColumn('refresh_runs.started_at', '>', 'channels.last_refreshed_at'))
            ->groupBy('refresh_runs.channel_id')
            ->selectRaw('refresh_runs.channel_id as channel_id, count(*) as failed')
            ->pluck('failed', 'channel_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return $channels
            ->filter(function (Channel $channel) use ($failedSinceSuccess, $failuresInARow, $staleBefore): bool {
                if (($failedSinceSuccess[$channel->id] ?? 0) >= $failuresInARow) {
                    return true;
                }

                $lastGood = $channel->last_refreshed_at ?? $channel->created_at;

                return $lastGood !== null && $lastGood->lt($staleBefore);
            })
            ->values();
    }

    /**
     * Enabled weekly channels whose last closed week the model never answered
     * for, so it was settled by length once the grace days ran out. True
     * until the next week is decided.
     *
     * @param  Channels<int, Channel>  $channels
     * @return Collection<int, string>
     */
    private function settledByLength(Channels $channels): Collection
    {
        $weekly = $channels->filter(fn (Channel $channel): bool => $channel->isPickedWeekly());

        if ($weekly->isEmpty()) {
            return new Collection;
        }

        $lastClosedWeek = now()->startOfWeek(Carbon::MONDAY)->subWeek()->toDateString();

        $channelIds = ChannelDigest::query()
            ->whereIn('channel_id', $weekly->modelKeys())
            ->where('method', ChannelDigest::METHOD_LENGTH)
            ->whereDate('week_starts_on', '>=', $lastClosedWeek)
            ->pluck('channel_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return $weekly
            ->filter(fn (Channel $channel): bool => in_array($channel->id, $channelIds, true))
            ->map(fn (Channel $channel): string => $channel->display_name)
            ->values();
    }

    /**
     * @return array{text: string, link: string|null, href: string|null}
     */
    private function line(string $text, ?string $link = null, ?string $href = null): array
    {
        return ['text' => $text, 'link' => $link, 'href' => $href];
    }
}
