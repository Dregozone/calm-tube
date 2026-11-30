<?php

use App\Models\Channel;
use App\Models\ChannelDigest;
use App\Services\ChannelRefresher;
use App\Services\HealthReport;
use App\Services\YouTube\DataApiClient;
use App\Support\HealthCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->actingAs(calmUser());
});

function healthCheck(string $label): HealthCheck
{
    return collect(app(HealthReport::class)->checks())
        ->firstOrFail(fn (HealthCheck $check): bool => $check->label === $label);
}

it('is linked from settings and renders every line', function (): void {
    $this->freezeTime();

    calmChannel(['last_refreshed_at' => now()]);

    $page = $this->get(route('health.show'))->assertOk();

    foreach (app(HealthReport::class)->checks() as $check) {
        $page->assertSee($check->label)->assertSee($check->detail);
    }

    $page->assertSee('data-health="ok"', escape: false)
        ->assertSee(route('feed'), escape: false);

    $this->get(route('appearance.edit'))->assertSee(route('health.show'), escape: false);
});

it('shows a not-ok line as not ok', function (): void {
    config()->set('calm-tube.api_key');

    $this->get(route('health.show'))
        ->assertSee('data-health="not-ok"', escape: false)
        ->assertSee('Not set');
});

describe('refreshes and channels', function (): void {
    it('is ok when every enabled channel refreshed recently', function (): void {
        calmChannel(['last_refreshed_at' => now()->subHour()]);

        expect(healthCheck('Refreshes')->ok)->toBeTrue()
            ->and(healthCheck('Channels')->ok)->toBeTrue();
    });

    it('names a failing channel and a stale one', function (): void {
        Channel::factory()->create(['title' => 'Broken One', 'last_refreshed_at' => now(), 'last_refresh_error' => 'Feed 500']);
        Channel::factory()->create(['title' => 'Quiet One', 'last_refreshed_at' => now()->subDays(3)]);

        expect(healthCheck('Channels'))
            ->ok->toBeFalse()
            ->detail->toContain('Failing: Broken One')
            ->detail->toContain('Quiet One');
    });

    it('is not ok when nothing has refreshed for a day', function (): void {
        calmChannel(['last_refreshed_at' => now()->subDays(2)]);

        expect(healthCheck('Refreshes')->ok)->toBeFalse();
    });

    it('ignores disabled channels', function (): void {
        calmChannel(['last_refreshed_at' => now()]);
        Channel::factory()->disabled()->create(['last_refresh_error' => 'Old error']);

        expect(healthCheck('Channels')->ok)->toBeTrue();
    });
});

describe('the feed', function (): void {
    it('is ok when the last refresh used the feed', function (): void {
        Cache::forever(ChannelRefresher::UPLOADS_USED_AT_KEY, now()->subDay()->toIso8601String());
        Cache::forever(ChannelRefresher::FEED_ANSWERED_AT_KEY, now()->toIso8601String());

        expect(healthCheck('RSS feed')->ok)->toBeTrue();
    });

    it('is not ok when the last refresh fell back to the uploads playlist', function (): void {
        Cache::forever(ChannelRefresher::FEED_ANSWERED_AT_KEY, now()->subDay()->toIso8601String());
        Cache::forever(ChannelRefresher::UPLOADS_USED_AT_KEY, now()->toIso8601String());

        expect(healthCheck('RSS feed'))
            ->ok->toBeFalse()
            ->detail->toContain('fell back to the uploads playlist');
    });

    it('is recorded by a refresh that uses the feed', function (): void {
        fakeFeed();
        fakeVideosList();
        fakeShortsProbe();
        fakeThumbnailDownloads();
        $channel = calmChannel();

        app(ChannelRefresher::class)->refresh($channel);

        expect(Cache::get(ChannelRefresher::FEED_ANSWERED_AT_KEY))->not->toBeNull();
    });
});

describe('the API', function (): void {
    it('says whether a key is set', function (?string $key, bool $ok): void {
        config()->set('calm-tube.api_key', $key);

        expect(healthCheck('API key')->ok)->toBe($ok);
    })->with([
        'set' => ['test-api-key', true],
        'missing' => [null, false],
    ]);

    it('shows the quota used today out of the limit', function (): void {
        Http::fake(['www.googleapis.com/youtube/v3/videos*' => Http::response(youtubeFixture('videos.list-single.json'))]);
        app(DataApiClient::class)->videos([CALM_VIDEO_ID]);

        expect(healthCheck('Quota today'))
            ->ok->toBeTrue()
            ->detail->toContain('1 of 10,000 units');

        config()->set('calm-tube.quota.daily_limit', 1);

        expect(healthCheck('Quota today')->ok)->toBeFalse();
    });
});

describe('the weekly pick', function (): void {
    it('is ok when the model made the last pick', function (): void {
        ChannelDigest::factory()->create(['method' => ChannelDigest::METHOD_AI]);

        expect(healthCheck('Weekly pick')->ok)->toBeTrue();
    });

    it('is not ok when the last week had to be settled by length', function (): void {
        ChannelDigest::factory()->create(['method' => ChannelDigest::METHOD_AI, 'created_at' => now()->subWeek()]);
        ChannelDigest::factory()->create(['method' => ChannelDigest::METHOD_LENGTH, 'created_at' => now()]);

        expect(healthCheck('Weekly pick')->ok)->toBeFalse();
    });

    it('has nothing to judge before any week is picked', function (): void {
        expect(healthCheck('Weekly pick')->ok)->toBeNull();
    });
});

describe('the reading list', function (): void {
    beforeEach(function (): void {
        config()->set('services.reading_list', ['url' => 'https://pa.test', 'identifier' => 'me', 'token' => 'secret']);
    });

    it('is ok when it synced recently', function (): void {
        Cache::forever('calm-tube.reading-list.refreshed_at', now()->subHour()->toIso8601String());

        expect(healthCheck('Reading list')->ok)->toBeTrue();
    });

    it('is not ok when it has never synced', function (): void {
        expect(healthCheck('Reading list')->ok)->toBeFalse();
    });
});

it('says plainly that backups are not recorded', function (): void {
    expect(healthCheck('Backup'))
        ->ok->toBeNull()
        ->detail->toBe('Not recorded.');
});
