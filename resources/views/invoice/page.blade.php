<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ $issuer !== null ? __('invoice.title', ['issuer' => $issuer], $locale) : __('invoice.heading', [], $locale) }}</title>
@vite(['resources/css/pay.css'])
</head>
<body>
<main class="pay" data-state="open">
@if ($testMode)
<p class="pay__banner" role="note">{{ __('invoice.test_mode', [], $locale) }}</p>
@endif
<section class="pay__card">
@if ($issuer !== null)
<h1 class="pay__merchant">{{ $issuer }}</h1>
@endif
<h2 class="pay__subheading">{{ __('invoice.heading', [], $locale) }}</h2>
<dl class="pay__facts">
@if ($number !== null)
<div class="pay__fact"><dt>{{ __('invoice.number', [], $locale) }}</dt><dd>{{ $number }}</dd></div>
@endif
@if ($issuedOn !== null)
<div class="pay__fact"><dt>{{ __('invoice.issued_on', [], $locale) }}</dt><dd>{{ $issuedOn }}</dd></div>
@endif
@if ($dueOn !== null)
<div class="pay__fact"><dt>{{ __('invoice.due_on', [], $locale) }}</dt><dd>{{ $dueOn }}</dd></div>
@endif
<div class="pay__fact"><dt>{{ __('invoice.status_label', [], $locale) }}</dt><dd>{{ __('invoice.status.'.$status, [], $locale) }}</dd></div>
</dl>
@if ($number === null)
<p class="pay__note" role="status">{{ __('invoice.not_issued', [], $locale) }}</p>
@endif
<h3 class="pay__subheading">{{ __('invoice.items', [], $locale) }}</h3>
<ul class="pay__lines">
@foreach ($lines as $line)
<li class="pay__line">
<p class="pay__line-title">{{ __('invoice.kind.'.$line['kind'], [], $locale) }}@if ($line['quantity'] > 1) × {{ $line['quantity'] }}@endif</p>
<p class="pay__hint">{{ $line['period'] }}</p>
<dl class="pay__amounts">
<div><dt>{{ __('invoice.net', [], $locale) }}</dt><dd>{{ $line['net'] }}</dd></div>
<div><dt>{{ __('invoice.tax', [], $locale) }}</dt><dd>{{ $line['tax'] }}</dd></div>
<div><dt>{{ __('invoice.gross', [], $locale) }}</dt><dd>{{ $line['gross'] }}</dd></div>
</dl>
</li>
@endforeach
</ul>
<dl class="pay__amounts pay__amounts--total">
<div><dt>{{ __('invoice.net_total', [], $locale) }}</dt><dd>{{ $net }}</dd></div>
<div><dt>{{ __('invoice.tax_total', [], $locale) }}</dt><dd>{{ $tax }}</dd></div>
<div><dt>{{ __('invoice.gross_total', [], $locale) }}</dt><dd>{{ $gross }}</dd></div>
</dl>
@if ($pdf === 'available')
<a class="pay__button" href="/p/invoice/{{ $token }}/pdf">{{ __('invoice.download', [], $locale) }}</a>
@elseif ($pdf === 'not_ready')
<p class="pay__note" role="status">{{ __('invoice.pdf_not_ready', [], $locale) }}</p>
@endif
<p class="pay__hint">{{ __('invoice.buyer_note', [], $locale) }}</p>
</section>
</main>
</body>
</html>
