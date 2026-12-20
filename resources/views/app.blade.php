<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        $path = request()->path();
        $navTitle = str_starts_with($path, 'account') ? __('ui.nav-account') : (str_starts_with($path, 'domains') ? __('ui.nav-domains') : __('ui.nav-uploads'));
    @endphp
    <title>{{ $navTitle }} · {{ config('app.name') }}</title>
    @vite(['resources/js/app.ts'])
</head>
<body>
<div id="app"></div>
<form id="logout-form" method="post" action="{{ route('logout') }}" hidden>@csrf</form>
<script type="application/json" id="boot">@json($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)</script>
</body>
</html>
