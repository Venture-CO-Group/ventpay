<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language a response is written in (owner decision of 2026-09-28).
 *
 * Chosen by `Accept-Language` among the product's locales — for the API the
 * calling app's, for the admin the person's own browser. English is the
 * default and the fallback; Hungarian is translated; the other product locales
 * are recognised and fall back to English until their files exist, so adding
 * one is a translation, not a code change.
 *
 * What it changes is WORDING — validation messages, the admin's texts. Never a
 * contract: problem `type`s, field names and codes are the same in every
 * language, because a client branches on them.
 */
final class SetRequestLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $supported */
        $supported = Config::get('ventpay.locales.supported', ['en']);
        /** @var list<string> $translated */
        $translated = Config::get('ventpay.locales.translated', []);

        // Chosen among the languages the text can actually BE in — the
        // default and the translated ones. A recognised locale without its
        // files is not a candidate: a browser asking for German first and
        // Hungarian second gets Hungarian, not English labelled German.
        // Everything that names a language — Content-Language, the admin's
        // <html lang>, the screen's own bundle — then says the truth. A new
        // translation is its files plus one line in `translated`.
        $candidates = array_values(array_unique([$supported[0], ...array_intersect($translated, $supported)]));

        $locale = $request->hasHeader('Accept-Language')
            ? ($request->getPreferredLanguage($candidates) ?? $candidates[0])
            : $candidates[0];

        // `getPreferredLanguage` answers with a region (`hu_HU`) when the
        // caller asked for one; the product's locales are languages.
        $locale = strtolower(substr($locale, 0, 2));

        if (! in_array($locale, $candidates, true)) {
            $locale = $candidates[0];
        }

        App::setLocale($locale);

        $response = $next($request);

        // Said out loud, and cacheable per language: a shared cache must not
        // hand one caller's Hungarian to another's English. (An idempotent
        // replay is labelled with THIS request's language; only 2xx bodies
        // are replayed, and they carry data, not translated text.)
        $response->headers->set('Content-Language', $locale);
        $response->setVary(array_values(array_unique([...$response->getVary(), 'Accept-Language'])));

        return $response;
    }
}
