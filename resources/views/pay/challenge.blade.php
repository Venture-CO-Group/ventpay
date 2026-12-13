<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ __('pay.messages.challenge.title', [], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="challenge">
<section class="pay__card">
<h1 class="pay__merchant">{{ __('pay.messages.challenge.title', [], $locale) }}</h1>
<p class="pay__note" role="status">{{ __('pay.messages.challenge.body', [], $locale) }}</p>
{{-- A plain link, not a form and not a redirect: a new top-level navigation is not bound by this page's
     form-action, so the bank's pages may follow each other freely (V6b review). --}}
<a class="pay__button" href="{{ $link }}" rel="noreferrer">{{ __('pay.messages.challenge.button', [], $locale) }}</a>
</section>
</main>
</body>
</html>
