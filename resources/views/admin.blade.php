<!doctype html>
<html lang="{{ app()->getLocale() }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- dev.* is noindex by Caddy; this is the second belt, on every deployment. --}}
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title inertia>ventPay</title>
    @vite(['resources/js/admin/main.ts'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
