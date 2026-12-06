<?php

use App\Ai\Agents\DescriptionSummarizer;
use App\Models\Channel;
use App\Models\Video;
use App\Services\DescriptionSummaries;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Prompts\AgentPrompt;

const SPONSORED_DESCRIPTION = "Why do arch bridges stand for centuries? We look at thrust lines, abutments and the Roman bridges still carrying traffic today.\n\nThis video is sponsored by SomeVPN, use code BRIDGES for 20% off: https://example.com/vpn\nFollow me: https://example.com/socials\nMerch: https://example.com/merch";

function summarizable(array $attributes = [], bool $optedIn = true): Video
{
    $channel = Channel::factory()->create(['summarizes_descriptions' => $optedIn]);

    return Video::factory()->for($channel)->create([
        'title' => 'How arch bridges actually work',
        'description' => SPONSORED_DESCRIPTION,
        ...$attributes,
    ]);
}

it('stores a summary once and never asks again', function (): void {
    $this->travelTo('2026-12-06 10:00:00');
    DescriptionSummarizer::fake([['summary' => 'How arches carry load through compression, and why Roman bridges still stand.']]);
    $video = summarizable();
    $summaries = app(DescriptionSummaries::class);

    $first = $summaries->summarize($video);
    $second = $summaries->summarize($video->fresh());

    expect($first)->toBe('How arches carry load through compression, and why Roman bridges still stand.')
        ->and($second)->toBe($first)
        ->and($video->fresh()->summarized_at->toDateTimeString())->toBe('2026-12-06 10:00:00');
    DescriptionSummarizer::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'How arch bridges actually work')
        && str_contains($prompt->prompt, 'thrust lines'));
});

it('never changes the archived description', function (): void {
    DescriptionSummarizer::fake([['summary' => 'About arches.']]);
    $video = summarizable();

    app(DescriptionSummaries::class)->summarize($video);

    expect($video->fresh()->description)->toBe(SPONSORED_DESCRIPTION);
});

it('stores nothing when the model cannot be reached, so a later visit can ask again', function (): void {
    DescriptionSummarizer::fake(fn () => throw ProviderConnectionException::forProvider('ollama'));
    $video = summarizable();

    expect(app(DescriptionSummaries::class)->summarize($video))->toBeNull()
        ->and($video->fresh()->summarized_at)->toBeNull()
        ->and(app(DescriptionSummaries::class)->wants($video->fresh()))->toBeTrue();
});

it('marks a video summarized when the model has nothing to say about it', function (): void {
    DescriptionSummarizer::fake([['summary' => '  ']]);
    $video = summarizable();

    expect(app(DescriptionSummaries::class)->summarize($video))->toBeNull()
        ->and($video->fresh()->summarized_at)->not->toBeNull()
        ->and($video->fresh()->description_summary)->toBeNull();
});

it('skips descriptions that are empty or very short', function (?string $description): void {
    DescriptionSummarizer::fake()->preventStrayPrompts();
    $video = summarizable(['description' => $description]);

    expect(app(DescriptionSummaries::class)->summarize($video))->toBeNull()
        ->and($video->fresh()->summarized_at)->toBeNull();
    DescriptionSummarizer::assertNeverPrompted();
})->with([
    'empty' => [null],
    'very short' => ['Links below. Subscribe!'],
]);

it('skips channels that are not switched on for summaries', function (): void {
    DescriptionSummarizer::fake()->preventStrayPrompts();
    $video = summarizable(optedIn: false);

    expect(app(DescriptionSummaries::class)->wants($video))->toBeFalse()
        ->and(app(DescriptionSummaries::class)->summarize($video))->toBeNull();
    DescriptionSummarizer::assertNeverPrompted();
});
