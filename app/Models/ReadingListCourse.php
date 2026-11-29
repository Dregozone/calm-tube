<?php

namespace App\Models;

use App\Support\ReadingListNotes;
use Carbon\CarbonImmutable;
use Database\Factories\ReadingListCourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * A course on Personal Assistant's reading list (category "Course"), as it
 * last answered.
 *
 * Replaced wholesale on every refresh, like ReadingListItem. Courses are
 * usually ordinary websites, so nothing here is archived or played.
 *
 * @property int $id
 * @property int $reading_list_id
 * @property string $title
 * @property string|null $url
 * @property string|null $notes
 * @property string|null $resume_url
 * @property string|null $resume_note
 * @property CarbonImmutable|null $progress_recorded_at
 * @property int $important
 * @property int $urgent
 * @property int|null $estimated_minutes
 * @property int $percent_complete
 * @property int $position
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read int $priority
 * @property-read string|null $duration_for_humans
 * @property-read int|null $minutes_left
 * @property-read string|null $time_left_for_humans
 * @property-read string|null $continue_url
 * @property-read HtmlString $notes_html
 */
#[Fillable([
    'reading_list_id',
    'title',
    'url',
    'notes',
    'important',
    'urgent',
    'estimated_minutes',
    'percent_complete',
    'position',
    'resume_url',
    'resume_note',
    'progress_recorded_at',
])]
class ReadingListCourse extends Model
{
    /** @use HasFactory<ReadingListCourseFactory> */
    use HasFactory;

    /**
     * The reading list's category for a course, compared case-insensitively
     * and without surrounding spaces.
     */
    public const string CATEGORY = 'Course';

    public static function isCourse(?string $category): bool
    {
        return $category !== null && strcasecmp(trim($category), self::CATEGORY) === 0;
    }

    /**
     * "6 h 30 m", "6 h" or "45 m".
     */
    public static function formatMinutes(?int $minutes): ?string
    {
        if ($minutes === null || $minutes <= 0) {
            return null;
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => "{$rest} m",
            $rest === 0 => "{$hours} h",
            default => "{$hours} h {$rest} m",
        };
    }

    /**
     * Done as far as Calm Tube is concerned: the same mark as a finished
     * reading list video.
     */
    public function isFinished(): bool
    {
        return $this->percent_complete >= (int) config('calm-tube.reading_list.done_percent');
    }

    public function isInProgress(): bool
    {
        return $this->percent_complete > 0 && ! $this->isFinished();
    }

    public function isNotStarted(): bool
    {
        return $this->percent_complete === 0;
    }

    /**
     * Personal Assistant's priority: important × urgent.
     *
     * @return Attribute<int, never>
     */
    protected function priority(): Attribute
    {
        return Attribute::get(fn (): int => $this->important * $this->urgent);
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function durationForHumans(): Attribute
    {
        return Attribute::get(fn (): ?string => self::formatMinutes($this->estimated_minutes));
    }

    /**
     * What is left of the estimate at the progress recorded so far.
     *
     * @return Attribute<int|null, never>
     */
    protected function minutesLeft(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->estimated_minutes === null || $this->estimated_minutes <= 0) {
                return null;
            }

            return (int) ceil($this->estimated_minutes * (100 - min(100, $this->percent_complete)) / 100);
        });
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function timeLeftForHumans(): Attribute
    {
        return Attribute::get(fn (): ?string => self::formatMinutes($this->minutes_left));
    }

    /**
     * The lesson you saved as where you are up to, or else the course itself.
     *
     * @return Attribute<string|null, never>
     */
    protected function continueUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->resume_url ?? $this->url);
    }

    /**
     * The notes as safe HTML: Personal Assistant keeps them as rich text, and
     * none of that markup is trusted.
     *
     * @return Attribute<HtmlString, never>
     */
    protected function notesHtml(): Attribute
    {
        return Attribute::get(fn (): HtmlString => app(ReadingListNotes::class)->toHtml($this->notes));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reading_list_id' => 'integer',
            'important' => 'integer',
            'urgent' => 'integer',
            'estimated_minutes' => 'integer',
            'percent_complete' => 'integer',
            'position' => 'integer',
            'progress_recorded_at' => 'datetime',
        ];
    }
}
