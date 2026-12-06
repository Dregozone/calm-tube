<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Models\Video;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Writes the channels you follow and what you have watched to one JSON file.
 *
 * Portable and small: YouTube ids rather than database ids, archived titles
 * as you first saw them, and no images. Not a backup (that is
 * `backup:email-db`), but something another tool can read.
 */
class ExportLibraryCommand extends Command
{
    protected $signature = 'calm:export {path? : Where to write the JSON file}';

    protected $description = 'Export channels and watch history as JSON';

    public function handle(): int
    {
        $path = (string) ($this->argument('path') ?? storage_path('app/exports/calm-tube-'.now()->format('Y-m-d-His').'.json'));

        $channels = $this->channels();
        $watched = $this->watched();

        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'exported_at' => now()->toIso8601String(),
            'channels' => $channels,
            'watched' => $watched,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $this->info(sprintf('Exported %d channels and %d watched videos to %s.', count($channels), count($watched), $path));

        return self::SUCCESS;
    }

    /**
     * @return list<array{id: string, title: string, custom_name: string|null, handle: string|null, enabled: bool, followed: bool, settings: array<string, mixed>}>
     */
    private function channels(): array
    {
        return array_values(Channel::query()
            ->with('group')
            ->orderBy('title')
            ->get()
            ->map(fn (Channel $channel): array => [
                'id' => $channel->youtube_channel_id,
                'title' => $channel->title,
                'custom_name' => $channel->custom_name,
                'handle' => $channel->handle,
                'enabled' => $channel->is_enabled,
                'followed' => $channel->is_followed,
                'settings' => [
                    'group' => $channel->group?->name,
                    'playback_rate' => $channel->playback_rate,
                    'outro_seconds' => $channel->outro_seconds,
                    'sample_limit' => $channel->sample_limit,
                    'sample_period' => $channel->sample_period->value,
                    'sample_note' => $channel->sample_note,
                    'muted_words' => $channel->mutedWords(),
                    'snoozed_until' => $channel->snoozed_until?->toIso8601String(),
                ],
            ])
            ->all());
    }

    /**
     * @return list<array{id: string, title: string, channel_id: string, channel: string, published_at: string, watched_at: string|null, duration_seconds: int|null}>
     */
    private function watched(): array
    {
        $watched = [];

        Video::query()
            ->with('channel')
            ->whereNotNull('watched_at')
            ->orderBy('watched_at')
            ->orderBy('id')
            ->each(function (Video $video) use (&$watched): void {
                $watched[] = [
                    'id' => $video->youtube_video_id,
                    'title' => $video->title,
                    'channel_id' => $video->channel->youtube_channel_id,
                    'channel' => $video->channel->display_name,
                    'published_at' => $video->published_at->toIso8601String(),
                    'watched_at' => $video->watched_at?->toIso8601String(),
                    'duration_seconds' => $video->duration_seconds,
                ];
            });

        return $watched;
    }
}
