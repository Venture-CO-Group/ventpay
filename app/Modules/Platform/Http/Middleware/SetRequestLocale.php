<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Closure;
use Illuminate\Contracts\Foundation\Application;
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
 *
 * MONEY DISPLAY IS A SECOND, WIDER CHOICE (HUMAN-QUEUE #98, owner decision
 * 2026-10-01). `App::setLocale()` above is capped to the TRANSLATED locales
 * for an honest reason: an untranslated one would show English text labelled
 * as something else. A localised NUMBER carries no such risk — German really
 * does group a thousand with a full stop whether or not this repository has
 * translated a single validation message into German — so `display` is
 * negotiated separately, against every one of #98's seven locales, and left
 * where `MoneyDisplay` (Platform's Domain layer, the only thing another
 * module may import) can read it without this class's own `Http` namespace
 * ever crossing a module boundary.
 */
final class SetRequestLocale
{
    public function __construct(private readonly Application $app) {}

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

        $locale = self::negotiate($request, $candidates);

        App::setLocale($locale);

        // The FULL supported list, not `$candidates` — `display` has no
        // translation file to be missing.
        $this->app->instance(MoneyDisplay::REQUEST_LOCALE, self::negotiate($request, $supported));

        $response = $next($request);

        // Said out loud, and cacheable per language: a shared cache must not
        // hand one caller's Hungarian to another's English. (An idempotent
        // replay is labelled with THIS request's language; only 2xx bodies
        // are replayed, and they carry data, not translated text.)
        $response->headers->set('Content-Language', $locale);
        $response->setVary(array_values(array_unique([...$response->getVary(), 'Accept-Language'])));

        return $response;
    }

    /**
     * @param  list<string>  $candidates
     */
    private static function negotiate(Request $request, array $candidates): string
    {
        $locale = $request->hasHeader('Accept-Language')
            ? ($request->getPreferredLanguage($candidates) ?? $candidates[0])
            : $candidates[0];

        // `getPreferredLanguage` answers with a region (`hu_HU`) when the
        // caller asked for one; the product's locales are languages.
        $locale = strtolower(substr($locale, 0, 2));

        return in_array($locale, $candidates, true) ? $locale : $candidates[0];
    }
}
