<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Vulpload') · {{ config('app.name') }}</title>
    @vite(['resources/js/auth.ts'])
</head>
<body>
<main class="container py-5" style="max-width: 28rem">
    <h1 class="h3 text-primary mb-4">Vulpload</h1>
    @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
    @yield('content')
</main>
</body>
</html>
