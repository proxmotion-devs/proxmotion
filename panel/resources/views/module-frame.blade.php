<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body>
    <div id="app"></div>
    <script nonce="{{ $nonce }}">{!! file_get_contents(resource_path('extensions/frame.js')) !!}</script>
    @if ($style !== null)
        <link rel="stylesheet" crossorigin="anonymous" href="{{ $style }}">
    @endif
    <script id="module-entry" type="module" crossorigin="anonymous" src="{{ $entry }}"></script>
</body>
</html>
