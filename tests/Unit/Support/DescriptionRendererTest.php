<?php

use App\Support\DescriptionRenderer;

beforeEach(function (): void {
    $this->renderer = new DescriptionRenderer;
});

it('turns a bare url into a link that cannot reach back', function (): void {
    $html = (string) $this->renderer->toHtml('Notes at https://example.com/paper.pdf for reference.');

    expect($html)->toContain('href="https://example.com/paper.pdf"')
        ->and($html)->toContain('rel="noopener noreferrer"')
        ->and($html)->toContain('target="_blank"');
});

it('escapes markup before it adds any of its own', function (string $description, string $forbidden): void {
    expect((string) $this->renderer->toHtml($description))->not->toContain($forbidden);
})->with([
    'a script tag' => ['Watch out <script>alert("xss")</script> here.', '<script>'],
    'an image with a handler' => ['<img src=x onerror=alert(1)>', '<img'],
    'an anchor of its own' => ['<a href="https://evil.test">click</a>', 'href="https://evil.test"'],
]);

it('leaves the surrounding text alone', function (): void {
    $html = (string) $this->renderer->toHtml('Read https://example.com/a then stop.');

    expect($html)->toStartWith('Read ')->toEndWith(' then stop.');
});

it('does not swallow the punctuation after a link', function (): void {
    $html = (string) $this->renderer->toHtml('See https://example.com/paper.pdf, page 4.');

    expect($html)->toContain('href="https://example.com/paper.pdf"')
        ->and($html)->toContain(', page 4.');
});

it('returns nothing for a description that is not there', function (?string $description): void {
    expect((string) $this->renderer->toHtml($description))->toBe('');
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ["  \n "],
]);

describe('timestamps', function (): void {
    it('turns m:ss, mm:ss and h:mm:ss into seek controls', function (string $timestamp, int $seconds): void {
        $html = (string) $this->renderer->toHtml("Skip to {$timestamp} for the good part.");

        expect($html)->toContain("data-calm-seek=\"{$seconds}\"")
            ->and($html)->toContain(">{$timestamp}</button>");
    })->with([
        'm:ss' => ['4:12', 252],
        'mm:ss' => ['14:05', 845],
        'h:mm:ss' => ['1:02:03', 3723],
    ]);

    it('leaves alone a timestamp beyond the end of the video', function (): void {
        $html = (string) $this->renderer->toHtml('Kick-off at 19:30, recap at 2:00.', durationSeconds: 600);

        expect($html)->not->toContain('data-calm-seek="1170"')
            ->and($html)->toContain('19:30')
            ->and($html)->toContain('data-calm-seek="120"');
    });

    it('allows any timestamp while the duration is unknown', function (): void {
        expect((string) $this->renderer->toHtml('At 59:00.'))->toContain('data-calm-seek="3540"');
    });

    it('does not read the numbers inside a url as a timestamp', function (): void {
        $html = (string) $this->renderer->toHtml('Slides at https://example.com/talk/12:30/slides and from 1:15.');

        expect($html)->toContain('href="https://example.com/talk/12:30/slides"')
            ->and($html)->not->toContain('data-calm-seek="750"')
            ->and($html)->toContain('data-calm-seek="75"');
    });

    it('ignores things that only look like a time', function (string $text): void {
        expect((string) $this->renderer->toHtml($text))->not->toContain('data-calm-seek');
    })->with([
        'seconds past 59' => ['Ratio 4:75 here'],
        'a ratio of three' => ['Shot at 16:9:4 on film'],
        'a time with a suffix' => ['Live at 12:30pm'],
        'part of a decimal' => ['Version 1.2:30'],
    ]);

    it('still escapes markup around a timestamp', function (): void {
        $html = (string) $this->renderer->toHtml('<b>0:30</b>');

        expect($html)->not->toContain('<b>')
            ->and($html)->toContain('data-calm-seek="30"');
    });
});

describe('chapters', function (): void {
    it('reads a chapter list that starts at 0:00', function (): void {
        $description = "A long one.\n\n0:00 Intro\n1:30 - The problem\n12:04 | The fix\n1:02:03 Questions\n\nThanks!";

        expect($this->renderer->chapters($description))->toBe([
            ['seconds' => 0, 'time' => '0:00', 'title' => 'Intro'],
            ['seconds' => 90, 'time' => '1:30', 'title' => 'The problem'],
            ['seconds' => 724, 'time' => '12:04', 'title' => 'The fix'],
            ['seconds' => 3723, 'time' => '1:02:03', 'title' => 'Questions'],
        ]);
    });

    it('reads chapters written with the time at the end of the line', function (): void {
        $chapters = $this->renderer->chapters("Intro (0:00)\nSetup - 2:10\nWrap up 9:59");

        expect(array_column($chapters, 'title'))->toBe(['Intro', 'Setup', 'Wrap up'])
            ->and(array_column($chapters, 'seconds'))->toBe([0, 130, 599]);
    });

    it('is not a chapter list unless it follows YouTube\'s rule', function (string $description): void {
        expect($this->renderer->chapters($description))->toBe([]);
    })->with([
        'fewer than three' => ["0:00 Intro\n5:00 End"],
        'not starting at zero' => ["0:10 Intro\n1:00 Middle\n2:00 End"],
        'no timestamps at all' => ["Just words\nand more words"],
    ]);

    it('drops chapters beyond the end of the video', function (): void {
        $chapters = $this->renderer->chapters("0:00 Intro\n1:00 Middle\n2:00 End\n45:00 Something else", durationSeconds: 300);

        expect(array_column($chapters, 'seconds'))->toBe([0, 60, 120]);
    });

    it('gives nothing for a description that is not there', function (): void {
        expect($this->renderer->chapters(null))->toBe([]);
    });
});
