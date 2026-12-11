<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Video;
use Illuminate\Support\Collection;

/**
 * Puts a channel's newly found videos straight onto the feed's Saved tab, for
 * channels you have asked to save everything from.
 *
 * Only ever applied to videos as they are first stored, by a refresh or a
 * backfill, never to what is already here. Switching it on leaves the
 * channel's unwatched videos where they are, switching it off unsaves
 * nothing, and a video you take off Saved by hand stays off. Runs after
 * Shorts detection, so a Short never carries the flag.
 */
class NewVideoSaver
{
    /**
     * @param  Collection<int, Video>  $videos
     */
    public function applyTo(Channel $channel, Collection $videos): int
    {
        if (! $channel->saves_new_videos_for_later || $videos->isEmpty()) {
            return 0;
        }

        $ids = $videos
            ->filter(fn (Video $video): bool => $video->is_short !== true && $video->saved_for_later_at === null)
            ->map(fn (Video $video): int => $video->getKey())
            ->values()
            ->all();

        if ($ids === []) {
            return 0;
        }

        return Video::query()->whereKey($ids)->update(['saved_for_later_at' => now()]);
    }
}
