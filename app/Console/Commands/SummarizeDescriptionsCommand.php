<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\DescriptionSummaries;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Summarizes a backlog of descriptions, newest first, on channels switched
 * on for it. The watch page does this one video at a time as you open them;
 * this is for catching up. Not scheduled: each summary costs a model call.
 */
class SummarizeDescriptionsCommand extends Command
{
    protected $signature = 'calm:summarize {--limit=20 : The most videos to summarize}';

    protected $description = 'Write short AI summaries of descriptions on opted-in channels';

    public function handle(DescriptionSummaries $summaries): int
    {
        $limit = max((int) $this->option('limit'), 1);
        $summarized = 0;
        $failed = 0;

        // Ids first, so marking videos summarized cannot shift a page of results.
        $ids = Video::query()
            ->whereNull('summarized_at')
            ->whereNotNull('description')
            ->whereHas('channel', fn (Builder $channel): Builder => $channel->where('summarizes_descriptions', true))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->pluck('id');

        foreach ($ids as $id) {
            if ($summarized + $failed >= $limit) {
                break;
            }

            $video = Video::query()->with('channel')->find($id);

            if (! $video instanceof Video || ! $summaries->wants($video)) {
                continue;
            }

            $summaries->summarize($video);

            $video->summarized_at === null ? $failed++ : $summarized++;
        }

        $this->info("Summarized {$summarized} ".str('video')->plural($summarized).'.');

        if ($failed > 0) {
            $this->warn("{$failed} could not be summarized; the model did not answer. They will be tried again.");
        }

        return self::SUCCESS;
    }
}
