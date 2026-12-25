<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('card.title', ['merchant' => $merchant], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="open">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('card.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
<h1 class="pay__merchant">{{ $merchant }}</h1>
<p class="pay__note">{{ __('card.plan', ['plan' => $plan], $locale) }}</p>
<h2 class="pay__subheading">{{ __('card.heading', [], $locale) }}</h2>
@if ($amount !== null)
<p class="pay__amount">{{ $amount }}</p>
<p class="pay__text">{{ __('card.amount_due', [], $locale) }}</p>
@endif
<p class="pay__text">{{ __('card.intro', ['merchant' => $merchant], $locale) }}</p>
<form method="post" action="" novalidate>
<button class="pay__button" type="submit">{{ __('card.button', [], $locale) }}</button>
</form>
<p class="pay__hint">{{ __('card.secure', [], $locale) }}</p>
</section>
</main>
</body>
</html>
