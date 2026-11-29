<?php

use App\Models\Channel;
use App\Models\Video;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
    $this->channel = calmChannel();
});

it('is reachable from the app', function (): void {
    $this->get(route('search'))
        ->assertOk()
        ->assertSee('data-calm-focus', escape: false);

    $this->get(route('feed'))->assertSee(route('search'), escape: false);
});

it('lists nothing until you type something', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Bridge foundations']);

    Livewire::test('pages::search')
        ->assertViewHas('videos', fn ($videos): bool => $videos === null)
        ->assertDontSee('Bridge foundations');
});

it('finds a match in the title or in the description', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Bridge foundations', 'description' => 'Concrete.']);
    Video::factory()->for($this->channel)->create(['title' => 'Something else', 'description' => 'All about bridge piers.']);
    Video::factory()->for($this->channel)->create(['title' => 'Soldering', 'description' => 'Irons.']);

    Livewire::test('pages::search', ['q' => 'BRIDGE'])
        ->assertSee('Bridge foundations')
        ->assertSee('Something else')
        ->assertDontSee('Soldering');
});

it('needs every word to match, in either field', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Bridge foundations', 'description' => 'Built on clay.']);
    Video::factory()->for($this->channel)->create(['title' => 'Bridge cables', 'description' => 'Steel.']);

    Livewire::test('pages::search', ['q' => '  bridge   clay '])
        ->assertSee('Bridge foundations')
        ->assertDontSee('Bridge cables');
});

it('never shows a Short, a hidden, unavailable or live video', function (): void {
    Video::factory()->for($this->channel)->short()->create(['title' => 'Bridge short']);
    Video::factory()->for($this->channel)->hidden()->create(['title' => 'Bridge hidden']);
    Video::factory()->for($this->channel)->live()->create(['title' => 'Bridge live']);
    Video::factory()->for($this->channel)->unavailable()->create(['title' => 'Bridge gone']);
    Video::factory()->for($this->channel)->create(['title' => 'Bridge kept']);

    Livewire::test('pages::search', ['q' => 'bridge'])
        ->assertSee('Bridge kept')
        ->assertDontSee('Bridge short')
        ->assertDontSee('Bridge hidden')
        ->assertDontSee('Bridge gone')
        ->assertDontSee('Bridge live');
});

it('includes videos from channels you no longer follow', function (): void {
    $disabled = Channel::factory()->disabled()->create();
    Video::factory()->for($disabled)->create(['title' => 'Bridge from the past']);

    Livewire::test('pages::search', ['q' => 'bridge'])->assertSee('Bridge from the past');
});

it('lists results newest first, whatever matches best', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Old bridge bridge bridge', 'published_at' => '2026-01-01 12:00:00']);
    Video::factory()->for($this->channel)->create(['title' => 'New bridge', 'published_at' => '2026-06-01 12:00:00']);

    Livewire::test('pages::search', ['q' => 'bridge'])
        ->assertSeeInOrder(['New bridge', 'Old bridge bridge bridge']);
});

it('takes % and _ literally', function (): void {
    Video::factory()->for($this->channel)->create(['title' => 'Save 100% of it']);
    Video::factory()->for($this->channel)->create(['title' => 'Save 1000 of it']);
    Video::factory()->for($this->channel)->create(['title' => 'snake_case names']);
    Video::factory()->for($this->channel)->create(['title' => 'snakeXcase names']);

    Livewire::test('pages::search', ['q' => '100%'])
        ->assertSee('Save 100% of it')
        ->assertDontSee('Save 1000 of it');

    Livewire::test('pages::search', ['q' => 'snake_case'])
        ->assertSee('snake_case names')
        ->assertDontSee('snakeXcase names');
});

it('narrows to one channel', function (): void {
    $other = Channel::factory()->create();
    Video::factory()->for($this->channel)->create(['title' => 'Bridge here']);
    Video::factory()->for($other)->create(['title' => 'Bridge there']);

    Livewire::test('pages::search', ['q' => 'bridge', 'channel' => CALM_CHANNEL_ID])
        ->assertSee('Bridge here')
        ->assertDontSee('Bridge there');
});

it('says so when nothing matches, and suggests nothing', function (): void {
    Livewire::test('pages::search', ['q' => 'zeppelin'])
        ->assertSee('Nothing in your archive matches “zeppelin”.')
        ->assertDontSee('YouTube');
});

it('pages through results and starts again from page one on a new search', function (): void {
    config()->set('calm-tube.feed.per_page', 2);
    Video::factory()->for($this->channel)->count(3)->create(['title' => 'Bridge part']);

    Livewire::test('pages::search', ['q' => 'bridge'])
        ->call('nextPage')
        ->assertViewHas('videos', fn ($videos): bool => $videos->count() === 1)
        ->set('q', 'part')
        ->assertViewHas('videos', fn ($videos): bool => $videos->currentPage() === 1);
});
