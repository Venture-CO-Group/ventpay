<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('onboarding.title', ['merchant' => $page->merchantName], $locale) }}</title>
@vite(['resources/js/onboarding/main.ts'])
</head>
<body>
{{-- Everything the script needs, as data: no inline script (CSP script-src 'self'). --}}
<div id="onboarding"
    data-merchant="{{ $page->merchantName }}"
    data-nonce="{{ $page->nonce }}"
    data-session-url="{{ route('onboarding.session', [], false) }}"
    data-return-url="{{ $page->returnUrl }}"
    data-components="{{ json_encode($components) }}"
    data-loader="{{ $loaderUrl ?? '' }}"
    data-locale="{{ $locale }}"
    data-test-mode="{{ $testMode ? '1' : '0' }}"
    data-labels="{{ json_encode($labels, JSON_UNESCAPED_UNICODE) }}"></div>
<noscript><p>{{ __('onboarding.page.failed', [], $locale) }}</p></noscript>
</body>
</html>
