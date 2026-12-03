<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ config('app.name') }}</title>
        {{-- Which model generation uses, so the screen can say so (DECISIONS.md §20). Never the key. --}}
        @php($claude = app(\App\Generation\Claude::class)->describe())
        <meta name="claude-mode" content="{{ $claude['mode'] }}" data-model="{{ $claude['model'] }}" data-ready="{{ $claude['ready'] ? 'true' : 'false' }}">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.ts'])
    </head>
    <body class="antialiased">
        <div id="app"></div>
    </body>
</html>
