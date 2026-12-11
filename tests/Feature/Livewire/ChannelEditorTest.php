<?php

use App\Models\Channel;
use App\Models\ChannelGroup;
use App\Models\Video;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
});

it('opens on an edit-channel event from anywhere on the page', function (): void {
    $channel = calmChannel(['custom_name' => 'Bridges Guy']);

    Livewire::test('channel-editor')
        ->dispatch('edit-channel', channelId: $channel->id)
        ->assertSet('editOpen', true)
        ->assertSet('customName', 'Bridges Guy');
});

it('tells the page that opened it when a channel is saved', function (): void {
    $channel = calmChannel();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->set('customName', 'Renamed')
        ->call('save')
        ->assertDispatched('channel-saved')
        ->assertSet('editOpen', false);

    expect($channel->fresh()->custom_name)->toBe('Renamed');
});

it('is on the feed, so a channel can be edited from a card', function (): void {
    Livewire::test('pages::feed')->assertSeeLivewire('channel-editor');
});

it('is on the channel list', function (): void {
    Livewire::test('pages::channels.index')->assertSeeLivewire('channel-editor');
});

describe('groups', function (): void {
    it('puts a channel in a new group', function (): void {
        $channel = calmChannel();

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->set('groupId', 'new')
            ->set('newGroupName', 'Learning')
            ->call('save')
            ->assertHasNoErrors();

        expect($channel->fresh()->group->name)->toBe('Learning');
    });

    it('puts a channel in an existing group, and takes it out again', function (): void {
        $group = ChannelGroup::factory()->create(['name' => 'Unwind']);
        $channel = calmChannel();
        Channel::factory()->create(['channel_group_id' => $group->id]);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->set('groupId', (string) $group->id)
            ->call('save');

        expect($channel->fresh()->channel_group_id)->toBe($group->id);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->assertSet('groupId', (string) $group->id)
            ->set('groupId', '')
            ->call('save');

        expect($channel->fresh()->channel_group_id)->toBeNull();
    });

    it('removes a group nobody is in any more', function (): void {
        $group = ChannelGroup::factory()->create();
        $channel = calmChannel(['channel_group_id' => $group->id]);

        Livewire::test('channel-editor')
            ->call('edit', $channel->id)
            ->set('groupId', '')
            ->call('save');

        expect(ChannelGroup::query()->count())->toBe(0);
    });

    it('needs a name for a new group', function (): void {
        Livewire::test('channel-editor')
            ->call('edit', calmChannel()->id)
            ->set('groupId', 'new')
            ->call('save')
            ->assertHasErrors('newGroupName');
    });

    it('refuses a group that does not exist', function (): void {
        Livewire::test('channel-editor')
            ->call('edit', calmChannel()->id)
            ->set('groupId', '999')
            ->call('save')
            ->assertHasErrors('groupId');
    });
});

it('leaves description summaries off until you switch them on', function (): void {
    $channel = calmChannel();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->assertSet('summarizeDescriptions', false)
        ->set('summarizeDescriptions', true)
        ->call('save');

    expect($channel->fresh()->summarizes_descriptions)->toBeTrue();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->assertSet('summarizeDescriptions', true)
        ->set('summarizeDescriptions', false)
        ->call('save');

    expect($channel->fresh()->summarizes_descriptions)->toBeFalse();
});

it('leaves saving new videos for later off until you switch it on', function (): void {
    $channel = calmChannel();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->assertSet('saveNewVideosForLater', false)
        ->set('saveNewVideosForLater', true)
        ->call('save');

    expect($channel->fresh()->saves_new_videos_for_later)->toBeTrue();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->assertSet('saveNewVideosForLater', true)
        ->set('saveNewVideosForLater', false)
        ->call('save');

    expect($channel->fresh()->saves_new_videos_for_later)->toBeFalse();
});

it('does not move what is already here when saving new videos for later is switched on', function (): void {
    $channel = calmChannel();
    $video = Video::factory()->for($channel)->create();

    Livewire::test('channel-editor')
        ->call('edit', $channel->id)
        ->set('saveNewVideosForLater', true)
        ->call('save');

    expect($video->fresh()->saved_for_later_at)->toBeNull();
});
