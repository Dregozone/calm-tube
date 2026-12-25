<?php

namespace App\Services\YouTube;

use App\Exceptions\VideoLookupException;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * Checks the undocumented Shorts probe against videos whose answer is known.
 *
 * "No Shorts ever" rests on HEAD youtube.com/shorts/{id} answering 200 for a
 * Short and redirecting otherwise. If YouTube changes that, detection falls
 * back to length quietly and the first sign would be Shorts in the feed. This
 * asks the probe about one known Short and one known long-form video, at most
 * once a day, and remembers a wrong answer until a check passes again.
 *
 * A probe that cannot answer (no network, a consent wall) is unknown, not
 * wrong: it neither raises nor clears the alarm, and the check is tried again
 * on the next refresh.
 *
 * Nor is a wrong answer about a video that is no longer public: YouTube
 * answers 200 for private and deleted videos too, exactly as for a Short. So
 * a wrong answer only counts once oEmbed confirms the video is still there;
 * otherwise the next video in the archive is asked about instead.
 */
class ShortsCanary
{
    public const string CHECKED_AT_KEY = 'calm-tube.shorts-canary.checked_at';

    public const string FAILURE_KEY = 'calm-tube.shorts-canary.failure';

    /**
     * How many archived videos of each kind to try before giving up.
     */
    private const int CANDIDATES = 3;

    public function __construct(
        private readonly ShortsDetector $detector,
        private readonly OEmbedClient $oEmbed,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('calm-tube.shorts.canary.enabled') && (bool) config('calm-tube.shorts.probe');
    }

    /**
     * Runs the check unless one has answered within the configured window.
     */
    public function checkIfDue(): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $last = $this->lastCheckedAt();

        if ($last instanceof CarbonImmutable && $last->gt(now()->subHours((int) config('calm-tube.shorts.canary.every_hours')))) {
            return;
        }

        $this->check();
    }

    /**
     * True if every known video got the right answer, false if any got the
     * wrong one, null if there was nothing to ask about or no answer.
     */
    public function check(): ?bool
    {
        $wrong = [];
        $answered = false;
        $unknown = false;

        foreach ([[true, $this->knownShorts()], [false, $this->knownLongVideos()]] as [$isShort, $videoIds]) {
            if ($videoIds === []) {
                continue;
            }

            [$videoId, $answer] = $this->ask($videoIds, $isShort);

            if ($answer === null) {
                $unknown = true;

                continue;
            }

            $answered = true;

            if ($answer !== $isShort) {
                $wrong[] = $isShort
                    ? __('the Short :id was taken for an ordinary video', ['id' => $videoId])
                    : __('the ordinary video :id was taken for a Short', ['id' => $videoId]);
            }
        }

        if ($wrong !== []) {
            $failure = implode('; ', $wrong);
            Cache::forever(self::FAILURE_KEY, $failure);
            Cache::forever(self::CHECKED_AT_KEY, now()->toIso8601String());

            Log::channel('calm')->warning('Shorts probe canary failed', ['failure' => $failure]);

            return false;
        }

        // Only a complete, correct answer clears a failure.
        if (! $answered || $unknown) {
            return null;
        }

        if (Cache::pull(self::FAILURE_KEY) !== null) {
            Log::channel('calm')->info('Shorts probe canary passed again');
        }

        Cache::forever(self::CHECKED_AT_KEY, now()->toIso8601String());

        return true;
    }

    /**
     * What the last wrong answer was, while the probe is still getting it
     * wrong.
     */
    public function failure(): ?string
    {
        $failure = Cache::get(self::FAILURE_KEY);

        return is_string($failure) && $failure !== '' ? $failure : null;
    }

    public function lastCheckedAt(): ?CarbonImmutable
    {
        $stored = Cache::get(self::CHECKED_AT_KEY);

        return is_string($stored) ? CarbonImmutable::instance(Date::parse($stored)) : null;
    }

    /**
     * The first answer that means something, and the video it is about. A
     * wrong answer about a video that is no longer public is passed over.
     *
     * @param  list<string>  $videoIds
     * @return array{string|null, bool|null}
     */
    private function ask(array $videoIds, bool $isShort): array
    {
        foreach ($videoIds as $videoId) {
            $answer = $this->detector->probe($videoId);

            if ($answer === null || $answer === $isShort || $this->isPublic($videoId)) {
                return [$videoId, $answer];
            }
        }

        return [null, null];
    }

    private function isPublic(string $videoId): bool
    {
        try {
            $this->oEmbed->lookup($videoId);
        } catch (VideoLookupException $exception) {
            Log::channel('calm')->info('Shorts probe canary passed over a video it could not confirm is public', [
                'video_id' => $videoId,
                'reason' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * The configured Short, or else the newest from the archive that only the
     * probe can have called one.
     *
     * @return list<string>
     */
    private function knownShorts(): array
    {
        $configured = $this->text(config('calm-tube.shorts.canary.short_video_id'));

        return $configured !== null ? [$configured] : $this->newest(
            Video::query()
                ->where('is_short', true)
                ->where('duration_seconds', '>', (int) config('calm-tube.shorts.fallback_max_seconds'))
                ->where('duration_seconds', '<=', (int) config('calm-tube.shorts.probe_max_seconds'))
        );
    }

    /**
     * The configured long video, or else the newest from the archive too long
     * to be a Short.
     *
     * @return list<string>
     */
    private function knownLongVideos(): array
    {
        $configured = $this->text(config('calm-tube.shorts.canary.long_video_id'));

        return $configured !== null ? [$configured] : $this->newest(
            Video::query()
                ->where('is_short', false)
                ->where('duration_seconds', '>', (int) config('calm-tube.shorts.probe_max_seconds'))
        );
    }

    /**
     * @param  Builder<Video>  $videos
     * @return list<string>
     */
    private function newest(Builder $videos): array
    {
        return array_values($videos
            ->whereNull('unavailable_at')
            ->latest('published_at')
            ->limit(self::CANDIDATES)
            ->get(['youtube_video_id'])
            ->map(fn (Video $video): string => $video->youtube_video_id)
            ->all());
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
