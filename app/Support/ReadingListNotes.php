<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Turns the notes Personal Assistant keeps on a reading list item, which
 * arrive as rich-text HTML, into plain text and then into safe HTML.
 *
 * Nothing of the original markup survives: the text is pulled out first,
 * escaped, and only line breaks and links to http(s) addresses are added
 * back, so nothing in a note can become markup of its own.
 */
class ReadingListNotes
{
    private const string URL_PATTERN = '\bhttps?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]]';

    /**
     * Blocks that start a new line when the markup is taken away.
     */
    private const string BLOCK_PATTERN = '~<\s*(?:br\s*/?|/\s*(?:p|div|li|h[1-6]|blockquote|pre|tr|ul|ol))\s*>~i';

    public function toText(?string $notes): string
    {
        if ($notes === null || trim($notes) === '') {
            return '';
        }

        $text = $notes;

        // Whatever a script or style held is not part of the note.
        $text = (string) preg_replace('~<\s*(script|style)\b[^>]*>.*?<\s*/\s*\1\s*>~is', '', $text);

        // A link whose words differ from its address keeps the address beside
        // them, since the markup carrying it is about to go.
        $text = (string) preg_replace_callback(
            '~<\s*a\b[^>]*\bhref\s*=\s*(["\'])(https?://[^"\']+)\1[^>]*>(.*?)<\s*/\s*a\s*>~is',
            function (array $match): string {
                $words = trim(strip_tags($match[3]));

                return $words === '' || $words === $match[2] ? $match[2] : "{$words} ({$match[2]})";
            },
            $text,
        );

        $text = (string) preg_replace('~<\s*li\b[^>]*>~i', '• ', $text);
        $text = (string) preg_replace(self::BLOCK_PATTERN, "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Non-breaking spaces from rich-text editors read as ordinary ones.
        $text = str_replace("\u{00A0}", ' ', $text);

        $lines = array_map(fn (string $line): string => trim((string) preg_replace('~[ \t]+~', ' ', $line)), explode("\n", $text));

        return trim((string) preg_replace("~\n{3,}~", "\n\n", implode("\n", $lines)));
    }

    public function toHtml(?string $notes): HtmlString
    {
        $text = $this->toText($notes);

        if ($text === '') {
            return new HtmlString('');
        }

        $linked = (string) preg_replace_callback(
            '~'.self::URL_PATTERN.'~i',
            fn (array $match): string => sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" class="underline underline-offset-2">%s</a>',
                $match[0],
                $match[0],
            ),
            e($text),
        );

        return new HtmlString(nl2br($linked, false));
    }
}
