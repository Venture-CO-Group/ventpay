<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('pay.title', ['merchant' => $merchantName], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="{{ $state }}">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('pay.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
<h1 class="pay__merchant">{{ $merchantName }}</h1>
@if ($description !== null)
<p class="pay__note">{{ $description }}</p>
@endif
<p class="pay__amount">{{ $amount }}</p>
<p class="pay__purpose">{{ $purpose }}</p>
@if ($state === 'open')
<form method="post" action="" novalidate>
@if ($mandateText !== null)
<h2 class="pay__note">{{ __('pay.mandate_heading', [], $locale) }}</h2>
<p class="pay__mandate">{{ $mandateText }}</p>
@if ($mandateDailyLimit !== null)
<p class="pay__mandate">{{ $mandateDailyLimit }}</p>
@endif
<label class="pay__accept"><input type="checkbox" name="accept_mandate" value="1"> <span>{{ __('pay.mandate_accept', ['merchant' => $merchantName], $locale) }}</span></label>
@endif
<button class="pay__button" type="submit">{{ __('pay.button', ['amount' => $amount], $locale) }}</button>
</form>
@if (count($cards) > 0 && $cardAction !== null && $mandateText !== null && $mandateDigest !== null)
<form method="post" action="{{ $cardAction }}" novalidate class="pay__cards">
<h2 class="pay__note">{{ __('pay.cards_heading', [], $locale) }}</h2>
<p class="pay__note">{{ __('pay.cards_intro', ['merchant' => $merchantName], $locale) }}</p>
@if ($cardError !== null)
<p class="pay__banner" role="alert">{{ $cardError }}</p>
@endif
@foreach ($cards as $card)
<label class="pay__accept"><input type="radio" name="payment_method" value="{{ $card['id'] }}"@if ($loop->first) checked @endif> <span>{{ $card['label'] }}</span></label>
@endforeach
<p class="pay__mandate">{{ $mandateText }}</p>
@if ($mandateDailyLimit !== null)
<p class="pay__mandate">{{ $mandateDailyLimit }}</p>
@endif
<label class="pay__accept"><input type="checkbox" name="accept_mandate" value="1"> <span>{{ __('pay.card_accept', ['merchant' => $merchantName], $locale) }}</span></label>
<input type="hidden" name="mandate_digest" value="{{ $mandateDigest }}">
<input type="hidden" name="attempt" value="{{ $attempt }}">
<button class="pay__button pay__button--secondary" type="submit">{{ __('pay.card_button', ['amount' => $amount], $locale) }}</button>
</form>
@endif
@else
<p class="pay__note" role="status">{{ __('pay.states.'.$state, [], $locale) }}</p>
@endif
</section>
</main>
</body>
</html>
