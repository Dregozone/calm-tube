<?php

use App\Models\Video;
use App\Models\VideoNote;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
    $this->video = Video::factory()->for(calmChannel())->create(['title' => 'Strip footings', 'description' => 'Archived.']);
});

it('is on the watch page', function (): void {
    VideoNote::factory()->for($this->video)->create(['body' => 'The bit on rebar spacing']);

    $this->get(route('videos.watch', $this->video))
        ->assertOk()
        ->assertSee('Your notes')
        ->assertSee('The bit on rebar spacing');
});

it('adds a note', function (): void {
    Livewire::test('video-notes', ['video' => $this->video])
        ->set('body', '  Footings need to go below the frost line.  ')
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('body', '')
        ->assertSee('Footings need to go below the frost line.');

    expect($this->video->notes()->sole())
        ->body->toBe('Footings need to go below the frost line.')
        ->at_seconds->toBeNull();
});

it('pins a note to the moment the player is at, as a timestamp that plays from there', function (): void {
    Livewire::test('video-notes', ['video' => $this->video])
        ->call('pinTo', 860)
        ->assertSee('at 14:20')
        ->set('body', 'The answer')
        ->call('add')
        ->assertSee('data-calm-seek="860"', escape: false)
        ->assertSet('atSeconds', null);

    expect($this->video->notes()->sole()->at_seconds)->toBe(860);
});

it('refuses an empty note', function (): void {
    Livewire::test('video-notes', ['video' => $this->video])
        ->set('body', '   ')
        ->call('add')
        ->assertHasErrors('body');

    expect(VideoNote::query()->count())->toBe(0);
});

it('edits a note', function (): void {
    $note = VideoNote::factory()->for($this->video)->create(['body' => 'First go']);

    Livewire::test('video-notes', ['video' => $this->video])
        ->call('edit', $note->id)
        ->assertSet('editingBody', 'First go')
        ->set('editingBody', 'Second go')
        ->call('save')
        ->assertSet('editingId', null)
        ->assertSee('Second go');

    expect($note->fresh()->body)->toBe('Second go');
});

it('deletes a note emptied while editing', function (): void {
    $note = VideoNote::factory()->for($this->video)->create();

    Livewire::test('video-notes', ['video' => $this->video])
        ->call('edit', $note->id)
        ->set('editingBody', '')
        ->call('save');

    expect($note->fresh())->toBeNull();
});

it('deletes a note', function (): void {
    $note = VideoNote::factory()->for($this->video)->create(['body' => 'Not needed']);

    Livewire::test('video-notes', ['video' => $this->video])
        ->call('delete', $note->id)
        ->assertDontSee('Not needed');

    expect($note->fresh())->toBeNull();
});

it('never touches another video\'s notes', function (): void {
    $other = VideoNote::factory()->create();

    Livewire::test('video-notes', ['video' => $this->video])
        ->call('delete', $other->id)
        ->assertNotFound();

    expect($other->fresh())->not->toBeNull();
});

it('leaves the archived metadata alone', function (): void {
    Livewire::test('video-notes', ['video' => $this->video])
        ->set('body', 'Mine')
        ->call('add');

    expect($this->video->fresh())
        ->title->toBe('Strip footings')
        ->description->toBe('Archived.');
});

describe('the marker on a card', function (): void {
    it('shows on a video with a note', function (): void {
        VideoNote::factory()->for($this->video)->create();

        Livewire::test('video-card', ['video' => $this->video])
            ->assertSee('data-has-notes', escape: false);
    });

    it('stays off a video without one', function (): void {
        Livewire::test('video-card', ['video' => $this->video])
            ->assertDontSee('data-has-notes', escape: false);
    });

    it('shows on the feed without asking once per card', function (): void {
        VideoNote::factory()->for($this->video)->create();
        Video::factory()->for($this->video->channel)->count(5)->create();

        $this->get(route('feed', ['filter' => 'all']))
            ->assertSee('data-has-notes', escape: false);
    });
});

it('finds a video by the words in your notes', function (): void {
    VideoNote::factory()->for($this->video)->create(['body' => 'Check the rebar spacing at 14:20']);
    Video::factory()->for($this->video->channel)->create(['title' => 'Unrelated']);

    Livewire::test('pages::search')
        ->set('q', 'rebar')
        ->assertViewHas('videos', fn ($videos): bool => $videos->pluck('id')->all() === [$this->video->id]);
});
