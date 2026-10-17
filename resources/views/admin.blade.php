<!doctype html>
<html lang="{{ app()->getLocale() }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- dev.* is noindex by Caddy; this is the second belt, on every deployment. --}}
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title inertia>ventPay</title>
    {{-- The typefaces come with the design package (fonts.css), served from this origin: no third-party font host. --}}
    {{-- The page behind the app: never the browser's white, even past a scroll edge. --}}
    <style>*, *::before, *::after { box-sizing: border-box; } html, body { margin: 0; background: var(--vt-bg-base); color: var(--vt-text-primary); } body { font: var(--vt-type-body-s); -webkit-font-smoothing: antialiased; }</style>
    @vite(['resources/js/admin/main.ts'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
