<?php

namespace App\Services;

use App\Ai\Agents\DescriptionSummarizer;
use App\Models\Video;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes a video's two-sentence summary, once, on channels you switched it on for.
 *
 * The archived description is only read, never changed: the summary goes in
 * its own column. Once the model has answered, even with nothing usable, the
 * video is marked so it is never asked about again. If the model cannot be
 * reached, nothing is stored and nothing breaks; the next visit may ask again.
 */
class DescriptionSummaries
{
    /**
     * Whether this video should be put to the model: its channel is opted in,
     * it has not been summarized, and its description is long enough to be
     * worth condensing.
     */
    public function wants(Video $video): bool
    {
        return $video->summarized_at === null
            && $video->channel->summarizes_descriptions
            && mb_strlen(Str::squish((string) $video->description)) >= (int) config('calm-tube.summaries.min_chars');
    }

    /**
     * Returns the stored summary, asking the model first if it is wanted.
     */
    public function summarize(Video $video): ?string
    {
        if (! $this->wants($video)) {
            return $video->description_summary;
        }

        try {
            $response = DescriptionSummarizer::make()->prompt(
                $this->promptFor($video),
                provider: (string) config('calm-tube.ai.provider'),
                model: (string) config('calm-tube.ai.model'),
                timeout: (int) config('calm-tube.summaries.timeout'),
            );

            $summary = Str::limit(Str::squish((string) ($response['summary'] ?? '')), (int) config('calm-tube.summaries.max_chars'));
        } catch (Throwable $exception) {
            Log::channel('calm')->warning('Description summary could not ask the model', [
                'channel_id' => $video->channel->youtube_channel_id,
                'video_id' => $video->youtube_video_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $video->forceFill([
            'description_summary' => $summary === '' ? null : $summary,
            'summarized_at' => now(),
        ])->save();

        return $video->description_summary;
    }

    private function promptFor(Video $video): string
    {
        return sprintf(
            "Title: %s\n\nDescription:\n%s",
            $video->title,
            Str::limit((string) $video->description, (int) config('calm-tube.summaries.description_chars')),
        );
    }
}
