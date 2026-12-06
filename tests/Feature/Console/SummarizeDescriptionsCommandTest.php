<?php

use App\Ai\Agents\DescriptionSummarizer;
use App\Models\Channel;
use App\Models\Video;
use Laravel\Ai\Exceptions\ProviderConnectionException;

beforeEach(function (): void {
    $this->description = str_repeat('Thrust lines, abutments and the Roman bridges still carrying traffic. ', 4);
});

it('summarizes the newest videos on opted-in channels, up to the limit', function (): void {
    DescriptionSummarizer::fake([['summary' => 'Newest.'], ['summary' => 'Middle.']]);
    $channel = Channel::factory()->summarizingDescriptions()->create();
    $oldest = Video::factory()->for($channel)->create(['description' => $this->description, 'published_at' => now()->subDays(3)]);
    $middle = Video::factory()->for($channel)->create(['description' => $this->description, 'published_at' => now()->subDays(2)]);
    $newest = Video::factory()->for($channel)->create(['description' => $this->description, 'published_at' => now()->subDay()]);
    $optedOut = Video::factory()->create(['description' => $this->description, 'published_at' => now()]);

    $this->artisan('calm:summarize', ['--limit' => 2])
        ->expectsOutputToContain('Summarized 2 videos.')
        ->assertSuccessful();

    expect($newest->fresh()->description_summary)->toBe('Newest.')
        ->and($middle->fresh()->description_summary)->toBe('Middle.')
        ->and($oldest->fresh()->summarized_at)->toBeNull()
        ->and($optedOut->fresh()->summarized_at)->toBeNull();
});

it('says so when the model does not answer', function (): void {
    DescriptionSummarizer::fake(fn () => throw ProviderConnectionException::forProvider('ollama'));
    Video::factory()->for(Channel::factory()->summarizingDescriptions())->create(['description' => $this->description]);

    $this->artisan('calm:summarize')
        ->expectsOutputToContain('Summarized 0 videos.')
        ->expectsOutputToContain('1 could not be summarized')
        ->assertSuccessful();
});
