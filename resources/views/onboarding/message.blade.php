<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('onboarding.messages.'.$state.'.title', [], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="{{ $state }}">
<section class="pay__card">
<h1 class="pay__merchant">{{ __('onboarding.messages.'.$state.'.title', [], $locale) }}</h1>
<p class="pay__note" role="status">{{ __('onboarding.messages.'.$state.'.body', [], $locale) }}</p>
</section>
</main>
</body>
</html>
