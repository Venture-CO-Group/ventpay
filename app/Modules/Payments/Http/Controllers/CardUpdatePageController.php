<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkExhausted;
use App\Modules\Payments\Domain\CardUpdate\CardUpdatePage;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * `/p/card/{token}` (M7.6, ADR 0007): the customer's hosted card update page.
 * Outside every middleware group — no session, no cookie, no CSRF token: the
 * token is the only credential. Server-rendered, no script (CSP
 * `default-src 'none'`), never framed, never indexed, never cached.
 *
 * No card form here, ever (SAQ-A): the page's one button posts back to the
 * page, which opens the provider's setup-mode checkout and sends the
 * customer there through ventPay's own `/r/` address. The provider sends the
 * customer back to `/p/card/done` or `/p/card/canceled`, which carry no token.
 */
final class CardUpdatePageController
{
    public function __construct(
        private readonly CardUpdateLinks $links,
        private readonly Repository $config,
    ) {}

    public function show(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        $page = $this->links->page($token);

        return $page === null ? $this->message($request, null, 'not_found', 404) : $this->render($request, $page);
    }

    public function open(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        try {
            $opening = $this->links->open($token);
        } catch (CardUpdateLinkExhausted) {
            // Final for this link: a new one, not a retry.
            return $this->message($request, null, 'expired', 410);
        } catch (GatewayCallFailed|GatewayTakesNoNewCharges|UnsupportedCapability $unavailable) {
            // No answer from the provider, or no hosted card page to open:
            // nothing opened, and the customer may try again later.
            Log::warning('A card update link could not open the card page.', ['reason' => $unavailable::class]);

            return $this->message($request, null, 'unavailable', 503);
        }

        if ($opening === null) {
            return $this->message($request, null, 'not_found', 404);
        }

        if ($opening->redirectUrl === null) {
            return $this->render($request, $opening->page);
        }

        return redirect()->away($opening->redirectUrl, 303)->withHeaders($this->headers($this->locale($request, $opening->page->locale)));
    }

    public function done(Request $request): BaseResponse
    {
        return $this->message($request, null, 'done', 200);
    }

    public function canceled(Request $request): BaseResponse
    {
        return $this->message($request, null, 'canceled', 200);
    }

    private function render(Request $request, CardUpdatePage $page): Response
    {
        if (in_array($page->state, ['used', 'expired'], true)) {
            // ADR 0007: used or expired → 410, a friendly page.
            return $this->message($request, $page, $page->state, 410);
        }

        $locale = $this->locale($request, $page->locale);

        return response()->view('card.page', [
            'locale' => $locale,
            'merchant' => $page->merchantName,
            'plan' => $page->planName,
            // Formatted here, never computed in the page.
            'amount' => $page->amountDue === null ? null : MoneyDisplay::format($page->amountDue, $locale),
            'testMode' => ! $page->livemode,
        ])->withHeaders($this->headers($locale));
    }

    private function message(Request $request, ?CardUpdatePage $page, string $state, int $status): Response
    {
        $locale = $this->locale($request, $page?->locale);

        return response()->view('card.message', ['locale' => $locale, 'state' => $state], $status)
            ->withHeaders($this->headers($locale));
    }

    /** Only the address exactly as ventPay hands it out: no encoded form slips past the log redaction. */
    private function canonical(Request $request, string $token): bool
    {
        return strtok($request->getRequestUri(), '?') === '/p/card/'.$token;
    }

    /** The link's language when its issuer named one, else the browser's. */
    private function locale(Request $request, ?string $chosen): string
    {
        /** @var list<string> $supported */
        $supported = $this->config->get('ventpay.locales.supported', ['en']);

        if ($chosen !== null && in_array($chosen, $supported, true)) {
            return $chosen;
        }

        return (string) ($request->getPreferredLanguage($supported) ?? $supported[0]);
    }

    /**
     * ADR 0007: never framed, never indexed, never cached, no referrer to
     * carry the token; the form may lead only here and to the provider's
     * hosted page (`form-action` follows redirects).
     *
     * @return array<string, string>
     */
    private function headers(string $locale): array
    {
        $formAction = trim((string) $this->config->get('ventpay.payments.card_update.form_action', ''));

        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'"
                .($formAction === '' ? '' : ' '.$formAction)."; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Language' => $locale,
        ];
    }
}
