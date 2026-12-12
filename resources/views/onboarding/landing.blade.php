<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('onboarding.title', ['merchant' => $merchantName], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="{{ $webView ? 'webview' : 'landing' }}">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('onboarding.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
<h1 class="pay__merchant">{{ $merchantName }}</h1>
@if ($webView)
<h2 class="pay__note">{{ __('onboarding.webview_title', [], $locale) }}</h2>
<p class="pay__note" role="status">{{ __('onboarding.webview_body', [], $locale) }}</p>
@else
<p class="pay__note">{{ __('onboarding.intro', ['merchant' => $merchantName], $locale) }}</p>
<form method="post" action="" novalidate>
<button class="pay__button" type="submit">{{ __('onboarding.start', [], $locale) }}</button>
</form>
@endif
<a class="pay__button pay__button--secondary" href="{{ $returnUrl }}" rel="noreferrer">{{ __('onboarding.back', [], $locale) }}</a>
</section>
</main>
</body>
</html>
