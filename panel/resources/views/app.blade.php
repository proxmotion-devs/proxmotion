<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- The panel's time when this page was written: resources/js/lib/serverClock.ts (docs/adr/0077). --}}
        <meta name="server-time" content="{{ now()->getTimestampMs() }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script nonce="{{ Vite::cspNonce() }}">
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Use the active theme across the viewport, with fallbacks before its CSS loads. --}}
        <style>
            html {
                background-color: var(--background, oklch(1 0 0));
            }

            html.dark {
                background-color: var(--background, oklch(0.145 0 0));
            }

            body {
                min-height: 100dvh;
            }
        </style>

        @php($branding = $page['props']['branding'] ?? [])

        @if (! empty($branding['favicon_url']))
            <link rel="icon" href="{{ $branding['favicon_url'] }}">
            <link rel="apple-touch-icon" href="{{ $branding['favicon_url'] }}">
        @else
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @endif

        @fonts

        @php($package = request()->attributes->get('themePackage'))
        @if (isset($package['script']))
            @foreach ($package['styles'] as $style)
                <link rel="stylesheet" href="{{ $style }}">
            @endforeach
            <script type="module" nonce="{{ Vite::cspNonce() }}" src="{{ $package['script'] }}"></script>
        @else
            @vite(['resources/css/app.css', 'resources/js/app.ts'])
        @endif
        @if (isset($package['appearance']))
            <style>{{ $package['appearance'] }}</style>
        @endif

        {{-- What the administrator adjusted in their theme (docs/adr/0113), checked by type in ThemeSettings.
             resources/js/lib/themeStyle.ts keeps it current. The branding below wins. --}}
        <style id="theme-settings">{!! $page['props']['themeSettings']['css'] ?? '' !!}</style>

        {{-- The colour of Panel settings > Branding (docs/adr/0053), validated as #rrggbb, in both modes.
             The focus ring (--ring) stays neutral: a pale or yellow brand colour would make keyboard focus invisible. --}}
        @if (! empty($branding['color']))
            <style>
                /* html: more specific than app.css, wherever the stylesheets end up. */
                html:root, html.dark {
                    --primary: {{ $branding['color'] }};
                    --primary-foreground: {{ $branding['color_foreground'] }};
                    --sidebar-primary: {{ $branding['color'] }};
                    --sidebar-primary-foreground: {{ $branding['color_foreground'] }};
                }
            </style>
        @endif

        <x-inertia::head>
            <title>{{ $page['props']['name'] ?? config('app.name') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
