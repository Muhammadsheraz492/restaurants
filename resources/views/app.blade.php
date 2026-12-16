<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @unless (config('app.search_indexing'))
    <meta name="robots" content="noindex, nofollow">
    @endunless
    {{-- The router rewrites these per screen (resources/js/lib/pageMeta.js);
         what is here is what a crawler or a slow load sees first. --}}
    <title>{{ config('app.name', 'Restaurant POS') }}</title>
    <meta name="description" content="{{ config('app.name', 'Restaurant POS') }} — point of sale, kitchen, delivery, inventory and accounts for restaurants.">
    <meta name="application-name" content="{{ config('app.name', 'Restaurant POS') }}">
    <meta name="theme-color" content="#5B4FCF">
    @php($faviconUrl = asset('favicon.png') . '?v=' . filemtime(public_path('favicon.png')))
    <link rel="icon" href="{{ $faviconUrl }}" type="image/png" sizes="512x512">
    <link rel="apple-touch-icon" href="{{ $faviconUrl }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700&display=swap" rel="stylesheet">
    @vite('resources/js/app.js')
</head>
<body class="h-full">
    <div id="app" class="h-full"></div>
</body>
</html>
