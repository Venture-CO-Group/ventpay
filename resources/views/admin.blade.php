<!doctype html>
<html lang="{{ app()->getLocale() }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- dev.* is noindex by Caddy; this is the second belt, on every deployment. --}}
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title inertia>ventPay</title>
    {{-- The family's three typefaces, as ventSSO loads them; the CSP already allows these two hosts. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
    {{-- The page behind the app: never the browser's white, even past a scroll edge. --}}
    <style>html, body { margin: 0; background: var(--vt-bg); }</style>
    @vite(['resources/js/admin/main.ts'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
