<?php

namespace App\Console\Commands;

use App\Enums\LiveStatus;
use App\Exceptions\YouTubeException;
use App\Models\Video;
use App\Services\VideoEnricher;
use App\Services\YouTube\DataApiClient;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Retries anything the API could not tell us about last time, re-checks
 * streams that were still running, and looks again at recent unwatched videos
 * in case they have gone or can no longer be played here.
 *
 * This is what makes a missing key or an exhausted quota self-healing: the
 * videos are already stored, and their durations fill in later without you
 * doing anything.
 */
class EnrichVideosCommand extends Command
{
    protected $signature = 'calm:enrich';

    protected $description = 'Fill in durations and live status, and recheck recent unwatched videos are still playable';

    public function handle(DataApiClient $api, VideoEnricher $enricher): int
    {
        $this->decideShorts($enricher);

        if (! $api->isConfigured()) {
            $this->info('No YouTube API key configured, so there is nothing to enrich.');

            return self::SUCCESS;
        }

        $pending = $this->pending();
        $recheck = $this->dueForRecheck();

        if ($pending->isEmpty() && $recheck->isEmpty()) {
            $this->info('Everything is already up to date.');

            return self::SUCCESS;
        }

        $checked = 0;

        // Missing details first, so a tight quota spends itself on those.
        foreach ([[$pending, true], [$recheck, false]] as [$videos, $detectShorts]) {
            foreach ($videos->chunk(50) as $batch) {
                $outcome = $this->lookUp($api, $enricher, $batch, $detectShorts);

                if ($outcome === null) {
                    break 2;
                }

                $checked += $outcome;
            }
        }

        $count = $checked;
        $this->info(sprintf('Checked %d %s.', $count, Str::plural('video', $count)));

        return self::SUCCESS;
    }

    /**
     * One batch, at one quota unit. Null means stop: what is left over waits
     * for tomorrow's quota rather than taking the units a refresh would need.
     *
     * @param  Collection<int, Video>  $batch
     */
    private function lookUp(DataApiClient $api, VideoEnricher $enricher, Collection $batch, bool $detectShorts): ?int
    {
        $headroom = (int) config('calm-tube.quota.enrich_headroom');

        if (! $api->canSpend(1, $headroom)) {
            $this->warn(sprintf(
                'Stopped with %d of %d quota units used today, leaving %d for refreshes. The rest waits for tomorrow.',
                $api->unitsUsedToday(),
                $api->dailyLimit(),
                $headroom,
            ));

            return null;
        }

        try {
            $enricher->enrich($batch);
        } catch (YouTubeException $exception) {
            $this->error($exception->getMessage());

            return null;
        }

        // A recheck is of videos already decided, and probing them again
        // every night would gain nothing.
        if ($detectShorts) {
            $enricher->detectShorts($batch);
        }

        return $batch->count();
    }

    /**
     * Finishes Shorts detection for videos that already have their API data.
     *
     * A refresh cut short after enrichment leaves these undecided, and an
     * undecided video is shown, so a haul of Shorts would sit in the feed.
     * Refreshes never revisit a stored video, so this is where they heal.
     * Needs no API key: detection never uses one.
     */
    private function decideShorts(VideoEnricher $enricher): void
    {
        $undecided = Video::query()
            ->whereNull('is_short')
            ->whereNotNull('enriched_at')
            ->whereNull('unavailable_at')
            ->where('live_status', LiveStatus::None)
            ->get();

        if ($undecided->isEmpty()) {
            return;
        }

        $enricher->detectShorts($undecided);

        $count = $undecided->count();
        $this->info(sprintf('Checked %d %s for Shorts.', $count, Str::plural('video', $count)));
    }

    /**
     * Videos with no API data yet, plus streams that may since have finished.
     *
     * Videos already known to be gone are left alone, so a deleted video is
     * not looked up forever.
     *
     * @return Collection<int, Video>
     */
    private function pending()
    {
        return Video::query()
            ->whereNull('unavailable_at')
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('enriched_at')
                ->orWhereIn('live_status', [LiveStatus::Live, LiveStatus::Upcoming]))
            ->get();
    }

    /**
     * Unwatched videos that may since have been deleted, made private, or
     * stopped being playable here, each looked at once a day at most.
     *
     * Only recent ones: a video you have left alone for months is not worth
     * a nightly lookup, and the watch page notices for itself if you open it.
     *
     * @return Collection<int, Video>
     */
    private function dueForRecheck()
    {
        return Video::query()
            ->whereNull('unavailable_at')
            ->whereNull('watched_at')
            ->whereNull('hidden_at')
            ->whereNotNull('enriched_at')
            ->where('live_status', LiveStatus::None)
            ->where('published_at', '>=', now()->subDays((int) config('calm-tube.availability.recheck_days')))
            ->where('enriched_at', '<=', now()->subHours((int) config('calm-tube.availability.recheck_after_hours')))
            ->get();
    }
}
