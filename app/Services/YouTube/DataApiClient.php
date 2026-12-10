<?php

namespace App\Services\YouTube;

use App\Enums\LiveStatus;
use App\Exceptions\ApiRequestException;
use App\Exceptions\QuotaExceededException;
use App\Support\ChannelData;
use App\Support\DiscoveredVideo;
use App\Support\FeedEntry;
use App\Support\VideoData;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only thing that talks to the YouTube Data API v3.
 *
 * Reads cost one quota unit per call regardless of how many ids or parts they
 * carry, so lookups are batched and search.list is never used.
 */
class DataApiClient
{
    private const string BASE_URL = 'https://www.googleapis.com/youtube/v3/';

    /**
     * Deliberately excludes snippet. It costs nothing extra, but it carries the
     * title and description, and having them in the response is a standing
     * invitation to overwrite the archived ones.
     */
    private const string VIDEO_PARTS = 'contentDetails,liveStreamingDetails,status';

    private const string CHANNEL_PARTS = 'snippet,contentDetails';

    /**
     * snippet is required here, unlike videos.list, because a playlist item is
     * the first and only source of a backfilled video's archived title,
     * description and thumbnail. Requesting it to create a row is fine;
     * requesting it to update one is what the archive rule forbids.
     */
    private const string PLAYLIST_PARTS = 'snippet,contentDetails';

    private const int BATCH_SIZE = 50;

    /**
     * Quota units each endpoint costs per request, whatever it carries. Every
     * endpoint this client calls is a one-unit list call; search.list, at a
     * hundred, is listed only so that using it one day is not free here.
     */
    private const array UNIT_COSTS = [
        'videos' => 1,
        'channels' => 1,
        'playlistItems' => 1,
        'search' => 100,
    ];

    /**
     * YouTube's quota day starts at midnight Pacific time, not ours.
     */
    private const string QUOTA_TIMEZONE = 'America/Los_Angeles';

    public function __construct(private readonly DurationParser $durations) {}

    public function isConfigured(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Units spent since YouTube's quota last reset, as counted by this app.
     * A request is counted whether or not it succeeded, because YouTube
     * charges for refused requests too.
     */
    public function unitsUsedToday(): int
    {
        return (int) Cache::get($this->quotaKey(), 0);
    }

    /**
     * YouTube refused a request for quota today, or this app has counted the
     * whole day's allowance spent.
     */
    public function isQuotaExhaustedToday(): bool
    {
        return Cache::get($this->quotaKey().'.exhausted') === true
            || $this->unitsUsedToday() >= $this->dailyLimit();
    }

    public function dailyLimit(): int
    {
        return (int) config('calm-tube.quota.daily_limit');
    }

    /**
     * Whether $units more can be spent and still leave $headroom unspent.
     */
    public function canSpend(int $units, int $headroom = 0): bool
    {
        return $this->unitsUsedToday() + $units <= $this->dailyLimit() - $headroom;
    }

    private function spend(string $endpoint): void
    {
        $key = $this->quotaKey();

        // Two days, so the counter outlives the Pacific day it counts.
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key, self::UNIT_COSTS[$endpoint] ?? 1);
    }

    private function quotaKey(): string
    {
        return 'calm-tube.quota.'.CarbonImmutable::now(self::QUOTA_TIMEZONE)->toDateString();
    }

    /**
     * Details for the given videos, keyed by video id.
     *
     * Ids YouTube does not return are simply absent: those videos have been
     * deleted, made private, or blocked.
     *
     * @param  list<string>  $ids
     * @return Collection<string, VideoData>
     */
    public function videos(array $ids): Collection
    {
        /** @var Collection<string, VideoData> $videos */
        $videos = collect();

        if ($ids === [] || ! $this->isConfigured()) {
            return $videos;
        }

        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            $payload = $this->get('videos', [
                'part' => self::VIDEO_PARTS,
                'id' => implode(',', $batch),
            ]);

            foreach ($this->items($payload) as $item) {
                $videoId = $this->text(data_get($item, 'id'));

                if ($videoId === null) {
                    continue;
                }

                $videos->put($videoId, $this->toVideoData($videoId, $item));
            }
        }

        return $videos;
    }

    /**
     * What is needed to archive videos seen for the first time away from any
     * channel's uploads, keyed by video id: a reading list video, say.
     *
     * snippet is requested because these rows do not exist yet. Like a
     * backfill, this is a video's first and only source of its archived
     * title, description and thumbnail; it must never be used to update one.
     *
     * @param  list<string>  $ids
     * @return Collection<string, DiscoveredVideo>
     */
    public function discoveredVideos(array $ids): Collection
    {
        /** @var Collection<string, DiscoveredVideo> $videos */
        $videos = collect();

        if ($ids === [] || ! $this->isConfigured()) {
            return $videos;
        }

        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            $payload = $this->get('videos', [
                'part' => 'snippet',
                'id' => implode(',', $batch),
            ]);

            foreach ($this->items($payload) as $item) {
                $videoId = $this->text(data_get($item, 'id'));
                $title = $this->text(data_get($item, 'snippet.title'));
                $published = $this->text(data_get($item, 'snippet.publishedAt'));
                $channelId = $this->text(data_get($item, 'snippet.channelId'));

                if ($videoId === null || $title === null || $published === null || $channelId === null) {
                    continue;
                }

                $videos->put($videoId, new DiscoveredVideo(
                    entry: new FeedEntry(
                        videoId: $videoId,
                        title: $title,
                        description: $this->text(data_get($item, 'snippet.description')),
                        publishedAt: CarbonImmutable::parse($published),
                        thumbnailUrl: $this->largestThumbnail(data_get($item, 'snippet.thumbnails')),
                    ),
                    channelId: $channelId,
                    channelTitle: $this->text(data_get($item, 'snippet.channelTitle')) ?? $channelId,
                ));
            }
        }

        return $videos;
    }

    /**
     * One page of a channel's uploads, newest first.
     *
     * The uploads playlist holds a channel's whole history, unlike the RSS
     * feed's fifteen entries, so this is how videos pushed out of that window
     * are recovered.
     *
     * @return array{entries: list<FeedEntry>, nextPageToken: ?string}
     */
    public function uploadsPage(string $playlistId, ?string $pageToken = null): array
    {
        if (! $this->isConfigured()) {
            return ['entries' => [], 'nextPageToken' => null];
        }

        $payload = $this->get('playlistItems', array_filter([
            'part' => self::PLAYLIST_PARTS,
            'playlistId' => $playlistId,
            'maxResults' => self::BATCH_SIZE,
            'pageToken' => $pageToken,
        ]));

        $entries = [];

        foreach ($this->items($payload) as $item) {
            $entry = $this->toEntry($item);

            if ($entry instanceof FeedEntry) {
                $entries[] = $entry;
            }
        }

        return [
            'entries' => $entries,
            'nextPageToken' => $this->text(data_get($payload, 'nextPageToken')),
        ];
    }

    private function toEntry(mixed $item): ?FeedEntry
    {
        $videoId = $this->text(data_get($item, 'contentDetails.videoId'))
            ?? $this->text(data_get($item, 'snippet.resourceId.videoId'));

        $title = $this->text(data_get($item, 'snippet.title'));

        // videoPublishedAt is when the video went up; snippet.publishedAt is
        // when it was added to the playlist, which can differ.
        $published = $this->text(data_get($item, 'contentDetails.videoPublishedAt'))
            ?? $this->text(data_get($item, 'snippet.publishedAt'));

        if ($videoId === null || $title === null || $published === null) {
            return null;
        }

        return new FeedEntry(
            videoId: $videoId,
            title: $title,
            description: $this->text(data_get($item, 'snippet.description')),
            publishedAt: CarbonImmutable::parse($published),
            thumbnailUrl: $this->largestThumbnail(data_get($item, 'snippet.thumbnails')),
        );
    }

    /**
     * The biggest variant present in the response, taken as given.
     *
     * YouTube only includes maxres for uploads that have one, so picking from
     * what is there avoids guessing at a URL that may not exist.
     */
    private function largestThumbnail(mixed $thumbnails): ?string
    {
        foreach (['maxres', 'standard', 'high', 'medium', 'default'] as $variant) {
            $url = $this->text(data_get($thumbnails, "{$variant}.url"));

            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    public function channelById(string $channelId): ?ChannelData
    {
        return $this->channel(['id' => $channelId]);
    }

    public function channelByHandle(string $handle): ?ChannelData
    {
        return $this->channel(['forHandle' => Str::start($handle, '@')]);
    }

    public function channelByUsername(string $username): ?ChannelData
    {
        return $this->channel(['forUsername' => $username]);
    }

    /**
     * Resolves any video to the channel that owns it, which is how a pasted
     * video link becomes a followable channel.
     *
     * This is the one place snippet is requested; there is no stored video for
     * it to corrupt.
     */
    public function channelIdForVideo(string $videoId): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $payload = $this->get('videos', ['part' => 'snippet', 'id' => $videoId]);

        return $this->text(data_get($this->items($payload), '0.snippet.channelId'));
    }

    /**
     * @param  array<string, string>  $lookup
     */
    private function channel(array $lookup): ?ChannelData
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $payload = $this->get('channels', ['part' => self::CHANNEL_PARTS, ...$lookup]);
        $item = data_get($this->items($payload), '0');

        $channelId = $this->text(data_get($item, 'id'));
        $title = $this->text(data_get($item, 'snippet.title'));

        if ($channelId === null || $title === null) {
            return null;
        }

        return new ChannelData(
            channelId: $channelId,
            title: $title,
            handle: $this->text(data_get($item, 'snippet.customUrl')),
            avatarUrl: $this->text(data_get($item, 'snippet.thumbnails.high.url'))
                ?? $this->text(data_get($item, 'snippet.thumbnails.default.url')),
            uploadsPlaylistId: $this->text(data_get($item, 'contentDetails.relatedPlaylists.uploads')),
        );
    }

    private function toVideoData(string $videoId, mixed $item): VideoData
    {
        $scheduledStartAt = $this->text(data_get($item, 'liveStreamingDetails.scheduledStartTime'));

        return new VideoData(
            videoId: $videoId,
            durationSeconds: $this->durations->toSeconds(
                $this->text(data_get($item, 'contentDetails.duration'))
            ),
            liveStatus: $this->liveStatus($item),
            scheduledStartAt: $scheduledStartAt === null
                ? null
                : CarbonImmutable::parse($scheduledStartAt),
            streamedAt: $this->streamedAt($item),
            isEmbeddable: $this->isEmbeddable($item),
        );
    }

    /**
     * When a stream that has finished went live. A premiere counts too: the
     * API describes one exactly as it does a stream.
     */
    private function streamedAt(mixed $item): ?CarbonImmutable
    {
        $startedAt = $this->text(data_get($item, 'liveStreamingDetails.actualStartTime'));

        if ($startedAt === null || $this->text(data_get($item, 'liveStreamingDetails.actualEndTime')) === null) {
            return null;
        }

        return CarbonImmutable::parse($startedAt);
    }

    /**
     * Whether YouTube's player will show this video on a site other than
     * YouTube. Owners can turn embedding off; an age-restricted video asks
     * for a sign-in the embed cannot give; a region block applies only if
     * calm-tube.availability.region says where you are.
     */
    private function isEmbeddable(mixed $item): bool
    {
        if (data_get($item, 'status.embeddable') === false) {
            return false;
        }

        if (data_get($item, 'contentDetails.contentRating.ytRating') === 'ytAgeRestricted') {
            return false;
        }

        $region = config('calm-tube.availability.region');

        if (! is_string($region) || $region === '') {
            return true;
        }

        $region = strtoupper($region);
        $blocked = data_get($item, 'contentDetails.regionRestriction.blocked');
        $allowed = data_get($item, 'contentDetails.regionRestriction.allowed');

        if (is_array($blocked) && in_array($region, $blocked, true)) {
            return false;
        }

        return ! is_array($allowed) || in_array($region, $allowed, true);
    }

    /**
     * Derived from liveStreamingDetails rather than snippet.liveBroadcastContent,
     * so the title never has to be in the response.
     */
    private function liveStatus(mixed $item): LiveStatus
    {
        $details = data_get($item, 'liveStreamingDetails');

        if (! is_array($details)) {
            return LiveStatus::None;
        }

        // Started and ended: an ordinary video now.
        if (isset($details['actualEndTime'])) {
            return LiveStatus::None;
        }

        if (isset($details['actualStartTime'])) {
            return LiveStatus::Live;
        }

        return isset($details['scheduledStartTime'])
            ? LiveStatus::Upcoming
            : LiveStatus::None;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $query): array
    {
        $response = $this->request()->get(self::BASE_URL.$endpoint, [
            ...$query,
            'key' => $this->apiKey(),
        ]);

        $this->spend($endpoint);

        if ($response->forbidden() && $this->isQuotaFailure($response)) {
            // Remembered for the rest of YouTube's day, so the feed can say so.
            Cache::put($this->quotaKey().'.exhausted', true, now()->addDays(2));

            throw QuotaExceededException::make();
        }

        if ($response->failed()) {
            throw ApiRequestException::status(
                $endpoint,
                $response->status(),
                $this->failureReason($response)
            );
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    private function request(): PendingRequest
    {
        return Http::retry(
            max((int) config('calm-tube.refresh.retries'), 1),
            (int) config('calm-tube.refresh.retry_delay'),
            fn (Throwable $exception): bool => $this->shouldRetry($exception),
            throw: false,
        )->timeout((int) config('calm-tube.refresh.timeout'));
    }

    /**
     * Retry a connection blip or an outage, never a refusal. Retrying a
     * rejected key or an exhausted quota only wastes time.
     */
    private function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof RequestException
            && $exception->response->serverError();
    }

    private function isQuotaFailure(Response $response): bool
    {
        return $this->failureReason($response) === 'quotaExceeded';
    }

    private function failureReason(Response $response): ?string
    {
        return $this->text($response->json('error.errors.0.reason'));
    }

    /**
     * @return list<mixed>
     */
    private function items(mixed $payload): array
    {
        $items = data_get($payload, 'items');

        return is_array($items) ? array_values($items) : [];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function apiKey(): ?string
    {
        return $this->text(config('calm-tube.api_key'));
    }
}
