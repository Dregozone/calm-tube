<?php

namespace App\Models;

use App\Services\YouTube\DurationParser;
use Carbon\CarbonImmutable;
use Database\Factories\VideoNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note of your own on a video, optionally pinned to a moment in it.
 * Separate from the archived metadata, which it never touches.
 *
 * @property int $id
 * @property int $video_id
 * @property string $body
 * @property int|null $at_seconds
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read string|null $at_for_humans
 */
#[Fillable(['body', 'at_seconds'])]
class VideoNote extends Model
{
    /** @use HasFactory<VideoNoteFactory> */
    use HasFactory;

    /** @return BelongsTo<Video, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * The moment as a timestamp, "14:20" or "1:02:05".
     *
     * @return Attribute<string|null, never>
     */
    protected function atForHumans(): Attribute
    {
        return Attribute::get(fn (): ?string => app(DurationParser::class)->toHuman($this->at_seconds));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'video_id' => 'integer',
            'at_seconds' => 'integer',
        ];
    }
}
