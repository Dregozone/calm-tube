<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Calm Tube') : config('app.name', 'Calm Tube') }}
</title>

<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

{{-- Added to a phone's home screen, it opens full screen onto the feed. No
     service worker: nothing here works offline, and nothing notifies. --}}
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#262626" media="(prefers-color-scheme: dark)">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Calm Tube">
<meta name="apple-mobile-web-app-status-bar-style" content="default">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
