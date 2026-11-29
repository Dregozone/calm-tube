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
 * Retries anything the API could not tell us about last time, and re-checks
 * streams that were still running.
 *
 * This is what makes a missing key or an exhausted quota self-healing: the
 * videos are already stored, and their durations fill in later without you
 * doing anything.
 */
class EnrichVideosCommand extends Command
{
    protected $signature = 'calm:enrich';

    protected $description = 'Fill in durations and live status for videos still missing them';

    public function handle(DataApiClient $api, VideoEnricher $enricher): int
    {
        $this->decideShorts($enricher);

        if (! $api->isConfigured()) {
            $this->info('No YouTube API key configured, so there is nothing to enrich.');

            return self::SUCCESS;
        }

        $videos = $this->pending();

        if ($videos->isEmpty()) {
            $this->info('Everything is already up to date.');

            return self::SUCCESS;
        }

        $headroom = (int) config('calm-tube.quota.enrich_headroom');
        $checked = 0;

        foreach ($videos->chunk(50) as $batch) {
            // One unit a batch. What is left over waits for tomorrow's quota
            // rather than taking the units a refresh would need.
            if (! $api->canSpend(1, $headroom)) {
                $this->warn(sprintf(
                    'Stopped with %d of %d quota units used today, leaving %d for refreshes. The rest waits for tomorrow.',
                    $api->unitsUsedToday(),
                    $api->dailyLimit(),
                    $headroom,
                ));

                break;
            }

            try {
                $enricher->enrich($batch);
            } catch (YouTubeException $exception) {
                $this->error($exception->getMessage());

                return self::SUCCESS;
            }

            $enricher->detectShorts($batch);
            $checked += $batch->count();
        }

        $count = $checked;
        $this->info(sprintf('Checked %d %s.', $count, Str::plural('video', $count)));

        return self::SUCCESS;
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
}
