<?php

it('links the web app manifest from every layout', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', escape: false)
        ->assertSee('apple-mobile-web-app-capable', escape: false);

    $this->actingAs(calmUser())
        ->get(route('feed'))
        ->assertOk()
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', escape: false)
        ->assertSee('name="theme-color"', escape: false);
});

it('opens the installed app on the feed, with icons that exist', function (): void {
    $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)
        ->name->toBe('Calm Tube')
        ->start_url->toBe('/feed')
        ->scope->toBe('/')
        ->display->toBe('standalone');

    expect(collect($manifest['icons'])->pluck('sizes')->all())->toContain('192x192', '512x512');
    expect(collect($manifest['icons'])->pluck('purpose')->all())->toContain('maskable');

    foreach ($manifest['icons'] as $icon) {
        expect(public_path(ltrim((string) $icon['src'], '/')))->toBeFile();
    }
});
