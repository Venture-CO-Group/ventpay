<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('cancel.done.'.$outcome.'.title', [], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="{{ $outcome }}">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('cancel.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
<h1 class="pay__merchant">{{ __('cancel.done.'.$outcome.'.title', [], $locale) }}</h1>
<p class="pay__note">{{ $service }} · {{ __('cancel.plan', ['plan' => $plan], $locale) }}</p>
@if ($outcome === 'offer_accepted')
<p class="pay__text" role="status">{{ __('cancel.done.offer_accepted.body', ['discount' => $offer ?? ''], $locale) }}</p>
@else
<p class="pay__text" role="status">{{ __('cancel.done.cancelled.body', ['date' => $date], $locale) }}</p>
<p class="pay__text">{{ __('cancel.money.'.$closingCharge, [], $locale) }}</p>
<p class="pay__text">{{ __('cancel.done.cancelled.resume', [], $locale) }}</p>
@endif
@if ($returnUrl !== null)
<p class="pay__back"><a class="pay__link" href="{{ $returnUrl }}">{{ __('cancel.done.back', [], $locale) }}</a></p>
@else
<p class="pay__note">{{ __('cancel.done.close', [], $locale) }}</p>
@endif
</section>
</main>
</body>
</html>
