<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Video;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Sets aside a channel's videos whose archived title has one of the words
 * you muted on it: "reacts", "LIVE", "#shorts".
 *
 * Reduce only, with no model: a case-insensitive substring of the title as
 * it was first archived, which never changes. Nothing is deleted or hidden.
 * A muted video is still archived and on its channel page under Muted, and
 * comes straight back when the word is taken off the list.
 *
 * A video you have watched or started is never muted, the same promise a
 * sample limit makes: a rule must not take back something you had already
 * opened.
 */
class ChannelMuter
{
    /**
     * Applies the channel's list to the given videos, as they are created.
     *
     * @param  Collection<int, Video>  $videos
     */
    public function applyTo(Channel $channel, Collection $videos): int
    {
        if ($videos->isEmpty()) {
            return 0;
        }

        return $this->decide($channel, $channel->videos()->whereKey($videos->map(fn (Video $video): int => $video->getKey())->all())->get());
    }

    /**
     * Applies the channel's list to everything it has archived, which is
     * what changing the list needs. Says how many videos are muted now.
     */
    public function apply(Channel $channel): int
    {
        $this->decide($channel, $channel->videos()->get());

        return $channel->videos()->muted()->count();
    }

    /**
     * @param  Collection<int, Video>  $videos
     */
    private function decide(Channel $channel, Collection $videos): int
    {
        [$muted, $kept] = $videos->partition(fn (Video $video): bool => ! $this->isTouched($video) && $channel->mutes($video->title));

        $this->mark($kept, null);
        $newlyMuted = $this->mark($muted, now());

        if ($newlyMuted > 0) {
            Log::channel('calm')->info('Muted videos by title', [
                'channel_id' => $channel->youtube_channel_id,
                'muted' => $newlyMuted,
            ]);
        }

        return $newlyMuted;
    }

    private function isTouched(Video $video): bool
    {
        return $video->watched_at !== null || $video->resume_seconds !== null;
    }

    /**
     * Writes only the rows whose state changes. A video newly muted leaves
     * any sample limit's decision too, so it never holds a place there; the
     * limit recalculates its day without it.
     *
     * @param  Collection<int, Video>  $videos
     */
    private function mark(Collection $videos, mixed $value): int
    {
        $ids = $videos
            ->filter(fn (Video $video): bool => ($video->muted_at !== null) !== ($value !== null))
            ->map(fn (Video $video): int => $video->getKey())
            ->values()
            ->all();

        if ($ids === []) {
            return 0;
        }

        $changes = $value === null ? ['muted_at' => null] : ['muted_at' => $value, 'sampled_out_at' => null];

        Video::query()->whereKey($ids)->update($changes);

        return count($ids);
    }
}
