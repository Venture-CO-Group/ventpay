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
@else
<p class="pay__note" role="status">{{ __('pay.states.'.$state, [], $locale) }}</p>
@endif
</section>
</main>
</body>
</html>
