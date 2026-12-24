<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('cancel.title', ['service' => $service], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="open">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('cancel.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
<h1 class="pay__merchant">{{ __('cancel.heading', [], $locale) }}</h1>
<p class="pay__note">{{ $service }} · {{ __('cancel.plan', ['plan' => $plan], $locale) }}</p>
<p class="pay__text">{{ __($paused ? 'cancel.access.paused' : 'cancel.access.default', ['date' => $date], $locale) }}</p>
<p class="pay__text">{{ __('cancel.money.'.$closingCharge, [], $locale) }}@if ($pastDue) {{ __('cancel.money_past_due', [], $locale) }}@endif</p>
<p class="pay__note">{{ __('cancel.statutory', [], $locale) }}</p>
<form method="post" action="" novalidate>
@if ($offerGone)
<p class="pay__banner" role="status">{{ __('cancel.offer.unavailable', [], $locale) }}</p>
@endif
<label class="pay__label" for="reason_code">{{ __('cancel.reason.label', [], $locale) }}</label>
<select class="pay__select" id="reason_code" name="reason_code">
<option value="">{{ __('cancel.reason.none', [], $locale) }}</option>
@foreach ($reasons as $code)
<option value="{{ $code }}">{{ __('cancel.reasons.'.$code, [], $locale) }}</option>
@endforeach
</select>
<label class="pay__label" for="reason_text">{{ __('cancel.reason.text_label', [], $locale) }}</label>
<textarea class="pay__textarea" id="reason_text" name="reason_text" rows="3" maxlength="500" aria-describedby="reason_hint"></textarea>
<p class="pay__hint" id="reason_hint">{{ __('cancel.reason.text_hint', [], $locale) }}</p>
@if ($offer !== null)
<section class="pay__offer" aria-labelledby="offer_heading">
<h2 class="pay__subheading" id="offer_heading">{{ __('cancel.offer.heading', [], $locale) }}</h2>
<p class="pay__text">{{ __('cancel.offer.intro', ['discount' => $offer], $locale) }}</p>
</section>
@endif
<div class="pay__choices">
<button class="pay__button pay__button--choice" type="submit" name="action" value="cancel">{{ __('cancel.cancel_button', [], $locale) }}</button>
@if ($offer !== null)
<button class="pay__button pay__button--choice" type="submit" name="action" value="accept_offer">{{ __('cancel.offer.accept', [], $locale) }}</button>
@endif
</div>
</form>
@if ($returnUrl !== null)
<p class="pay__back"><a class="pay__link" href="{{ $returnUrl }}">{{ __('cancel.back', [], $locale) }}</a></p>
@endif
</section>
</main>
</body>
</html>
