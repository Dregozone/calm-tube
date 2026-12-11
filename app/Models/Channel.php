<?php

namespace App\Models;

use App\Enums\SamplePeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\ChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * A YouTube channel you have chosen to follow.
 *
 * @property int $id
 * @property string $youtube_channel_id
 * @property string $title
 * @property string|null $custom_name
 * @property string|null $handle
 * @property string|null $avatar_url
 * @property string|null $avatar_path
 * @property string|null $uploads_playlist_id
 * @property bool $is_enabled
 * @property bool $is_followed
 * @property int|null $channel_group_id
 * @property CarbonImmutable|null $dormant_kept_at
 * @property float|null $playback_rate
 * @property int|null $outro_seconds
 * @property int|null $sample_limit
 * @property SamplePeriod $sample_period
 * @property string|null $sample_note
 * @property list<string>|null $muted_words
 * @property bool $summarizes_descriptions
 * @property bool $saves_new_videos_for_later
 * @property CarbonImmutable|null $snoozed_from
 * @property CarbonImmutable|null $snoozed_until
 * @property string|null $feed_etag
 * @property string|null $feed_last_modified
 * @property CarbonImmutable|null $last_refreshed_at
 * @property string|null $last_refresh_error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read string $display_name
 * @property-read float $effective_playback_rate
 */
#[Fillable([
    'youtube_channel_id',
    'title',
    'custom_name',
    'handle',
    'avatar_url',
    'avatar_path',
    'uploads_playlist_id',
    'is_enabled',
    'is_followed',
    'channel_group_id',
    'dormant_kept_at',
    'playback_rate',
    'outro_seconds',
    'sample_limit',
    'sample_period',
    'sample_note',
    'muted_words',
    'summarizes_descriptions',
    'saves_new_videos_for_later',
    'snoozed_from',
    'snoozed_until',
    'feed_etag',
    'feed_last_modified',
    'last_refreshed_at',
    'last_refresh_error',
])]
class Channel extends Model
{
    /** @use HasFactory<ChannelFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(function (Channel $channel): void {
            // The videos themselves go by database cascade, which fires no
            // model events, so their archived images are removed here.
            $channel->videos()->whereNotNull('thumbnail_path')->each(
                fn (Video $video) => $video->deleteArchivedThumbnail()
            );

            if ($channel->avatar_path !== null) {
                Storage::disk((string) config('calm-tube.images.disk'))->delete($channel->avatar_path);
            }
        });
    }

    /**
     * Channel ids are YouTube's, so URLs map one to one with youtube.com.
     */
    public function getRouteKeyName(): string
    {
        return 'youtube_channel_id';
    }

    /** @return HasMany<Video, $this> */
    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }

    /** @return BelongsTo<ChannelGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ChannelGroup::class, 'channel_group_id');
    }

    /** @return HasMany<ChannelDigest, $this> */
    public function digests(): HasMany
    {
        return $this->hasMany(ChannelDigest::class);
    }

    /** @return HasMany<RefreshRun, $this> */
    public function refreshRuns(): HasMany
    {
        return $this->hasMany(RefreshRun::class);
    }

    /** @return HasOne<Video, $this> */
    public function latestVideo(): HasOne
    {
        return $this->hasOne(Video::class)->latestOfMany('published_at');
    }

    /**
     * Disabled channels are not refreshed and do not appear in the feed.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->where('is_enabled', true);
    }

    /**
     * Channels you chose, as opposed to ones archived only because a video on
     * your reading list came from them.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeFollowed(Builder $query): void
    {
        $query->where('is_followed', true);
    }

    /**
     * Channels you have stopped watching: enabled, followed for longer than
     * the window, publishing in it, and with nothing watched in it. A channel
     * that posted nothing is quiet, not unwatched, so it is never listed.
     * "Keep" silences one for a whole window, after which it is asked about
     * again if still nothing has been watched.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeDormant(Builder $query, CarbonInterface $since): void
    {
        $query->enabled()
            ->followed()
            ->where('created_at', '<', $since)
            ->where(fn (Builder $kept): Builder => $kept
                ->whereNull('dormant_kept_at')
                ->orWhere('dormant_kept_at', '<', $since))
            ->whereHas('videos', fn (Builder $videos): Builder => $videos
                ->viewable()
                ->where('published_at', '>=', $since))
            ->whereDoesntHave('videos', fn (Builder $videos): Builder => $videos
                ->where('watched_at', '>=', $since));
    }

    /**
     * Your own name for the channel, falling back to the one YouTube gives it.
     *
     * @return Attribute<string, never>
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn (): string => $this->custom_name ?? $this->title);
    }

    /**
     * The speed every video on this channel plays at, normal unless you have
     * chosen otherwise. A rate that is no longer offered is ignored rather
     * than passed to the player, which would refuse it anyway.
     *
     * @return Attribute<float, never>
     */
    protected function effectivePlaybackRate(): Attribute
    {
        return Attribute::get(function (): float {
            /** @var list<float> $allowed */
            $allowed = config('calm-tube.player.playback_rates');

            return $this->playback_rate !== null && in_array($this->playback_rate, $allowed, true)
                ? $this->playback_rate
                : 1.0;
        });
    }

    /**
     * The muted words that mean anything: trimmed, lower-cased, no blanks
     * and no repeats.
     *
     * @return list<string>
     */
    public function mutedWords(): array
    {
        $words = array_map(
            fn (mixed $word): string => mb_strtolower(trim((string) $word)),
            $this->muted_words ?? [],
        );

        return array_values(array_unique(array_filter($words, fn (string $word): bool => $word !== '')));
    }

    /**
     * Whether an archived title has one of the muted words in it, anywhere
     * and in any case.
     */
    public function mutes(string $title): bool
    {
        $title = mb_strtolower($title);

        foreach ($this->mutedWords() as $word) {
            if (str_contains($title, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only some of this channel's uploads reach the feed.
     */
    public function isSampled(): bool
    {
        return $this->sample_limit !== null;
    }

    /**
     * Uploads are held until the week is over, then the best few are picked.
     */
    public function isPickedWeekly(): bool
    {
        return $this->isSampled() && $this->sample_period === SamplePeriod::Week;
    }

    /**
     * Nothing new from this channel reaches the feed until the snooze ends.
     */
    public function isSnoozed(): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until->isFuture();
    }

    /**
     * Whether a video published at this moment fell inside the last snooze,
     * however late it was discovered.
     */
    public function wasSnoozedAt(CarbonInterface $publishedAt): bool
    {
        return $this->snoozed_from !== null
            && $this->snoozed_until !== null
            && $publishedAt->gte($this->snoozed_from)
            && $publishedAt->lt($this->snoozed_until);
    }

    /**
     * What is already here stays; what is published from now until the snooze
     * ends never reaches the feed. Snoozing again extends it from now, keeping
     * the original start.
     */
    public function snooze(?int $days = null): void
    {
        $this->forceFill([
            'snoozed_from' => $this->isSnoozed() ? $this->snoozed_from : now(),
            'snoozed_until' => now()->addDays($days ?? (int) config('calm-tube.feed.snooze_days')),
        ])->save();
    }

    /**
     * Ends a snooze early. What was published during it stays out.
     */
    public function wake(): void
    {
        if ($this->isSnoozed()) {
            $this->forceFill(['snoozed_until' => now()])->save();
        }
    }

    public function hasRefreshError(): bool
    {
        return $this->last_refresh_error !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_followed' => 'boolean',
            'summarizes_descriptions' => 'boolean',
            'saves_new_videos_for_later' => 'boolean',
            'playback_rate' => 'float',
            'outro_seconds' => 'integer',
            'sample_limit' => 'integer',
            'sample_period' => SamplePeriod::class,
            'last_refreshed_at' => 'datetime',
            'snoozed_from' => 'datetime',
            'snoozed_until' => 'datetime',
            'dormant_kept_at' => 'datetime',
            'muted_words' => 'array',
        ];
    }
}
