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
    /** The language picker's choice: a plain, unencrypted two-letter cookie. */
    public const COOKIE = 'ventpay_locale';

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
        //
        // `scoped()`, not `instance()` (general review, PR #106 follow-up):
        // `scoped()` registers the key on the container's own
        // `scopedInstances` list, which Octane clears between requests
        // (`forgetScopedInstances()`) and Horizon's worker loop clears
        // between jobs the same way. A plain `instance()` binding sits
        // outside that list — correct on a one-process-per-request deploy,
        // where this middleware overwrites it anyway, but a liability the
        // moment the container itself outlives a single request, where
        // nothing would ever clear a value nobody's `SetRequestLocale` call
        // happened to overwrite.
        $this->app->scoped(MoneyDisplay::REQUEST_LOCALE, fn (): string => self::negotiate($request, $supported));

        $response = $next($request);

        // Said out loud, and cacheable per language: a shared cache must not
        // hand one caller's Hungarian to another's English.
        //
        // NO LONGER FULLY TRUE OF THE BODY (general review, PR #106
        // follow-up): `Content-Language` below is always THIS request's
        // wording locale, replay or not — `RequireIdempotencyKey` does not
        // store this header, every response sets it fresh. The BODY is a
        // different story since `display` (HUMAN-QUEUE #98): an idempotent
        // replay returns the ORIGINAL request's stored bytes unchanged, and
        // if that body carries a `Money`'s `display` field, that string is
        // in the ORIGINAL request's display locale — which a retry sent
        // with a different `Accept-Language` never gets to change. The
        // header and the body's `display` strings can therefore name two
        // different languages on a replay. `amount_minor`/`currency`, the
        // field a client may actually compute on, are unaffected either way
        // — `display` says so itself, in its own OpenAPI description.
        // A response that is in one language only (the public ÁSZF pages,
        // #113) says so itself and keeps it.
        if (! $response->headers->has('Content-Language')) {
            $response->headers->set('Content-Language', $locale);
        }
        // The picker's cookie decides it too, so a cache keys on both.
        $response->setVary(array_values(array_unique([...$response->getVary(), 'Accept-Language', 'Cookie'])));

        return $response;
    }

    /**
     * @param  list<string>  $candidates
     */
    private static function negotiate(Request $request, array $candidates): string
    {
        // A person's own choice — the admin's language picker writes it —
        // wins over what the browser sends, when it is a language on offer.
        $chosen = $request->cookies->get(self::COOKIE);

        if (is_string($chosen) && in_array($chosen, $candidates, true)) {
            return $chosen;
        }

        $locale = $request->hasHeader('Accept-Language')
            ? ($request->getPreferredLanguage($candidates) ?? $candidates[0])
            : $candidates[0];

        // `getPreferredLanguage` answers with a region (`hu_HU`) when the
        // caller asked for one; the product's locales are languages.
        $locale = strtolower(substr($locale, 0, 2));

        return in_array($locale, $candidates, true) ? $locale : $candidates[0];
    }
}
