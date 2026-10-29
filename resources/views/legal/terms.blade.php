<!DOCTYPE html>
<html lang="hu">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }} — {{ $version }} verzió</title>
<style>
/* No colour, no brand font: the reader's own system colours and font, so
   the page reads in light and dark mode alike and prints as plain text. */
:root { color-scheme: light dark; }
body { font-family: system-ui, sans-serif; line-height: 1.55; max-width: 46rem; margin: 0 auto; padding: 1.5rem 1rem 4rem; }
h1 { font-size: 1.6rem; line-height: 1.25; margin: 0 0 .5rem; }
h1.included { margin-top: 3.5rem; padding-top: 1.5rem; border-top: 2px solid currentColor; }
h2 { font-size: 1.2rem; margin: 2rem 0 .5rem; }
.meta { margin: .25rem 0; }
header { margin-bottom: 2rem; }
table { border-collapse: collapse; width: 100%; margin: 1rem 0; display: block; overflow-x: auto; }
th, td { border: 1px solid currentColor; padding: .35rem .5rem; text-align: left; vertical-align: top; }
a { color: inherit; overflow-wrap: anywhere; }
hr { border: 0; border-top: 1px solid currentColor; margin: 2.5rem 0; }
footer { margin-top: 3rem; font-size: .9rem; }
@media print {
  body { max-width: none; padding: 0; font-size: 11pt; }
  table { display: table; }
  h2, h3 { break-after: avoid; }
  tr, p { break-inside: avoid; }
  footer nav { display: none; }
}
</style>
</head>
<body>
<header>
<h1>{{ $title }}</h1>
<p class="meta"><strong>{{ $version }} verzió</strong> · Hatályos: {{ $effective }}{{ $isCurrent ? ' · ez a hatályos változat' : '' }}</p>
<p class="meta">Állandó cím: <a href="{{ $permalink }}">{{ $permalink }}</a></p>
<p class="meta">Szolgáltató: Venture CO Group Kft.</p>
</header>
<main>
{!! $body !!}
</main>
<footer>
<nav aria-label="Változatok">
<p>A hatályos változat: <a href="{{ $currentUrl }}">{{ $currentUrl }}</a></p>
<p>Közzétett változatok:</p>
<ul>
@foreach ($versions as $published)
<li><a href="{{ $published['url'] }}">{{ $published['version'] }}</a> — hatályos {{ $published['effective'] }}-tól</li>
@endforeach
</ul>
</nav>
</footer>
</body>
</html>
