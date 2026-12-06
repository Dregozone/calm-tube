<?php

use App\Models\Channel;
use App\Models\ChannelGroup;
use App\Models\Video;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->path = storage_path('framework/testing/exports/calm-tube.json');
});

afterEach(function (): void {
    File::deleteDirectory(dirname($this->path));
});

it('exports channels with their settings and watched videos with their archived titles', function (): void {
    $channel = Channel::factory()->create([
        'youtube_channel_id' => 'UCcalmchannel000000000001',
        'title' => 'Practical Engineering',
        'handle' => '@practical',
        'is_enabled' => false,
        'playback_rate' => 1.25,
        'muted_words' => ['Sponsor '],
        'channel_group_id' => ChannelGroup::query()->create(['name' => 'Learning'])->id,
    ]);
    Video::factory()->for($channel)->create([
        'youtube_video_id' => 'calmwatch01',
        'title' => 'Why bridges need foundations',
        'published_at' => '2026-03-01 10:00:00',
        'watched_at' => '2026-03-02 20:30:00',
    ]);
    Video::factory()->for($channel)->create(['watched_at' => null]);

    $this->artisan('calm:export', ['path' => $this->path])
        ->expectsOutputToContain('Exported 1 channels and 1 watched videos')
        ->assertSuccessful();

    $export = json_decode(File::get($this->path), true);

    expect($export)->toHaveKeys(['exported_at', 'channels', 'watched'])
        ->and($export['channels'])->toHaveCount(1)
        ->and($export['channels'][0])->toMatchArray([
            'id' => 'UCcalmchannel000000000001',
            'title' => 'Practical Engineering',
            'handle' => '@practical',
            'enabled' => false,
        ])
        ->and($export['channels'][0]['settings'])->toMatchArray([
            'group' => 'Learning',
            'playback_rate' => 1.25,
            'muted_words' => ['sponsor'],
        ])
        ->and($export['watched'])->toBe([[
            'id' => 'calmwatch01',
            'title' => 'Why bridges need foundations',
            'channel_id' => 'UCcalmchannel000000000001',
            'channel' => 'Practical Engineering',
            'published_at' => '2026-03-01T10:00:00+00:00',
            'watched_at' => '2026-03-02T20:30:00+00:00',
            'duration_seconds' => $channel->videos()->where('youtube_video_id', 'calmwatch01')->value('duration_seconds'),
        ]]);
});

it('leaves images out of the export', function (): void {
    Video::factory()->create([
        'watched_at' => now(),
        'thumbnail_url' => 'https://i.ytimg.com/vi/x/maxresdefault.jpg',
        'thumbnail_path' => 'thumbnails/x.jpg',
    ]);

    $this->artisan('calm:export', ['path' => $this->path])->assertSuccessful();

    expect(File::get($this->path))->not->toContain('thumbnail')->not->toContain('avatar');
});
