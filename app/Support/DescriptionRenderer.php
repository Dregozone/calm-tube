<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Turns an archived description into safe HTML with clickable links and
 * timestamps, and reads the chapter list out of it.
 *
 * Escaping happens first and markup is added afterwards, so nothing a
 * description contains can become markup of its own.
 */
class DescriptionRenderer
{
    private const string URL_PATTERN = '\bhttps?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]]';

    /**
     * m:ss, mm:ss or h:mm:ss, standing on its own: never part of a longer
     * number, a ratio like 16:9:4, or a word.
     */
    private const string TIMESTAMP_PATTERN = '(?<![\w:.])(?:(\d{1,2}):)?(\d{1,2}):(\d{2})(?![\w:])';

    /**
     * YouTube's own rule: at least three chapters, the first at 0:00.
     */
    private const int MINIMUM_CHAPTERS = 3;

    public function toHtml(?string $description, ?int $durationSeconds = null): HtmlString
    {
        if ($description === null || trim($description) === '') {
            return new HtmlString('');
        }

        $escaped = e($description);

        // One pass over both, so a URL is consumed whole before any number
        // inside it could be read as a timestamp.
        $linked = preg_replace_callback(
            '~(?<url>'.self::URL_PATTERN.')|(?<timestamp>'.self::TIMESTAMP_PATTERN.')~i',
            function (array $match) use ($durationSeconds): string {
                if ($match['url'] !== '') {
                    return sprintf(
                        '<a href="%s" target="_blank" rel="noopener noreferrer" class="underline underline-offset-2">%s</a>',
                        $match['url'],
                        $match['url'],
                    );
                }

                $seconds = $this->secondsIn($match['timestamp']);

                if ($seconds === null || ! $this->fits($seconds, $durationSeconds)) {
                    return $match[0];
                }

                return sprintf(
                    '<button type="button" data-calm-seek="%d" class="cursor-pointer font-medium underline underline-offset-2 tabular-nums">%s</button>',
                    $seconds,
                    $match[0],
                );
            },
            $escaped,
        );

        return new HtmlString($linked ?? $escaped);
    }

    /**
     * The chapter list, when the description has one: three or more lines
     * that start or end with a timestamp, in order, the first at 0:00.
     * Anything else is not a chapter list and gives nothing.
     *
     * @return list<array{seconds: int, time: string, title: string}>
     */
    public function chapters(?string $description, ?int $durationSeconds = null): array
    {
        if ($description === null || trim($description) === '') {
            return [];
        }

        $chapters = [];

        foreach (preg_split('/\R/u', $description) ?: [] as $line) {
            $chapter = $this->chapter(trim($line));

            if ($chapter === null || ! $this->fits($chapter['seconds'], $durationSeconds)) {
                continue;
            }

            $previous = end($chapters);

            if ($previous !== false && $chapter['seconds'] <= $previous['seconds']) {
                continue;
            }

            $chapters[] = $chapter;
        }

        if (count($chapters) < self::MINIMUM_CHAPTERS || $chapters[0]['seconds'] !== 0) {
            return [];
        }

        return $chapters;
    }

    /**
     * @return array{seconds: int, time: string, title: string}|null
     */
    private function chapter(string $line): ?array
    {
        $separators = '[\s\-–—:|.)\]]*';

        $patterns = [
            '~^[\-•*▶►]?\s*[(\[]?(?<time>'.self::TIMESTAMP_PATTERN.')'.$separators.'(?<title>.+)$~u',
            '~^(?<title>.+?)[\s\-–—:|(\[]*(?<time>'.self::TIMESTAMP_PATTERN.')[)\]]?$~u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $line, $match) !== 1) {
                continue;
            }

            $seconds = $this->secondsIn($match['time']);
            $title = trim($match['title']);

            if ($seconds === null || $title === '') {
                return null;
            }

            return ['seconds' => $seconds, 'time' => $match['time'], 'title' => $title];
        }

        return null;
    }

    private function secondsIn(string $timestamp): ?int
    {
        $parts = explode(':', $timestamp);

        return count($parts) === 3
            ? $this->seconds($parts[0], $parts[1], $parts[2])
            : $this->seconds('', $parts[0], $parts[1]);
    }

    private function seconds(string $hours, string $minutes, string $seconds): ?int
    {
        if ((int) $seconds > 59) {
            return null;
        }

        // In h:mm:ss the minutes are two digits and below an hour.
        if ($hours !== '' && (strlen($minutes) !== 2 || (int) $minutes > 59)) {
            return null;
        }

        return (int) $hours * 3600 + (int) $minutes * 60 + (int) $seconds;
    }

    /**
     * A timestamp past the end of the video is something else: a time of day,
     * a score, a reference to another video. Unknown durations allow anything.
     */
    private function fits(int $seconds, ?int $durationSeconds): bool
    {
        return $durationSeconds === null || $seconds < $durationSeconds;
    }
}
