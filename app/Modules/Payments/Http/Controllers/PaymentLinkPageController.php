<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\MerchantPayment\RequestKeyReused;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkCardChoice;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkExhausted;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkPage;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Problem\Conflict;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * `/m/pay/{token}` (Connect V4c, ADR 0012 7., 14. (d)(h); ADR 0007): the
 * guest's page of a payment link. Outside every middleware group — no
 * session, no cookie, no CSRF token: the token is the only credential, and a
 * page that may be forwarded shows nothing of the guest. Server-rendered,
 * with no script at all (CSP `default-src 'none'`); never framed.
 *
 * A GET only shows; opening the provider's hosted page is the form's POST,
 * so a link preview or a prefetch never expires the page a guest is on.
 */
final class PaymentLinkPageController
{
    /** Each state's HTTP status: a page that will take no money is gone (410). */
    private const STATUS = [
        'open' => 200,
        'processing' => 200,
        // ADR 0007: expired or used → 410 with a friendly page; a revoked
        // token answers as an unknown one (see render()).
        'paid' => 410,
        'expired' => 410,
    ];

    public function __construct(
        private readonly MerchantPaymentLinks $links,
        private readonly Repository $config,
    ) {}

    public function show(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->notFound($request);
        }

        $page = $this->links->page($token);

        return $page === null ? $this->notFound($request) : $this->render($request, $page, $token);
    }

    public function open(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->notFound($request);
        }

        try {
            $opening = $this->links->open($token, $request->input('accept_mandate') === '1', $this->locale($request));
        } catch (MerchantPaymentLinkExhausted) {
            // Final for this link: a new one, not a retry.
            return $this->message($request, 'exhausted', 410);
        } catch (GatewayCallFailed|Conflict $unavailable) {
            // No answer from the provider, or the merchant cannot take money
            // now: nothing opened, and the guest may try again later.
            Log::warning('A payment link could not be opened.', ['reason' => $unavailable::class]);

            return $this->message($request, 'unavailable', $unavailable instanceof Conflict ? 409 : 503);
        }

        if ($opening === null) {
            return $this->notFound($request);
        }

        if ($opening->redirectUrl === null) {
            return $this->render($request, $opening->page, $token);
        }

        return redirect()->away($opening->redirectUrl, 303)->withHeaders($this->headers($this->locale($request)));
    }

    /**
     * V6b (HUMAN-QUEUE #169 (b)): the guest pays with one of their own saved
     * cards, after agreeing to the merchant's terms on this page. The posted
     * mandate digest is the echo of the text they were shown; the attempt is
     * the page's, so a double submit is one payment. 422 re-shows the page
     * with what to fix; no answer from the provider is 503 and nothing was kept.
     */
    public function card(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token, '/card')) {
            return $this->notFound($request);
        }

        $choice = new MerchantPaymentLinkCardChoice(
            cardId: $this->text($request, 'payment_method'),
            acceptMandate: $request->input('accept_mandate') === '1',
            mandateDigest: $this->text($request, 'mandate_digest'),
            attempt: $this->text($request, 'attempt'),
        );

        try {
            $outcome = $this->links->payWithSavedCard($token, $choice, $this->locale($request));
        } catch (MerchantPaymentLinkExhausted) {
            return $this->message($request, 'exhausted', 410);
        } catch (GatewayCallFailed $failed) {
            Log::warning('A payment link could not be paid with a saved card.', ['reason' => $failed::class]);

            if (in_array($failed->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                return $this->message($request, 'unavailable', 503);
            }

            return $this->again($request, $token, 'card_not_available');
        } catch (RequestKeyReused|Conflict $conflict) {
            // The attempt was used for another card, or the merchant cannot
            // take money now: nothing was charged.
            Log::warning('A payment link could not be paid with a saved card.', ['reason' => $conflict::class]);

            return $this->message($request, 'unavailable', 409);
        }

        if ($outcome === null) {
            return $this->notFound($request);
        }

        if ($outcome->redirectUrl !== null && $this->isChallengeLink($outcome->redirectUrl)) {
            // The CSP's `form-action` also governs what a POST's redirect chain leads to; /r/ ends
            // at the bank's page, which the CSP does not name. A page with a link is a new
            // top-level navigation, and the bank's own hops are then free (V6b review).
            return response()->view('pay.challenge', ['locale' => $this->locale($request), 'link' => $outcome->redirectUrl])
                ->withHeaders($this->headers($this->locale($request)));
        }

        if ($outcome->redirectUrl !== null) {
            return redirect()->away($outcome->redirectUrl, 303)->withHeaders($this->headers($this->locale($request)));
        }

        return $this->render($request, $outcome->page, $token, $outcome->problem);
    }

    /** Where the provider's page sends the guest back: no token in it. */
    public function done(Request $request): BaseResponse
    {
        return $this->returned($request, 'done');
    }

    public function canceled(Request $request): BaseResponse
    {
        return $this->returned($request, 'canceled');
    }

    /**
     * The provider appends `payment_intent_client_secret` to the return address of a 3-D Secure
     * challenge: a credential. The page answers the query-bearing address with a redirect to the
     * bare one, so it does not stay in the history or reach a Referer (V6b review B1); the access
     * logs drop it at the edge.
     */
    private function returned(Request $request, string $state): BaseResponse
    {
        if ($request->getQueryString() !== null && $request->getQueryString() !== '') {
            return redirect('/m/pay/'.$state, 303)->withHeaders($this->headers($this->locale($request)));
        }

        return $this->message($request, $state, 200);
    }

    /** ventPay's own `/r/` address — what the interstitial links to. */
    private function isChallengeLink(string $url): bool
    {
        return str_starts_with((string) parse_url($url, PHP_URL_PATH), '/r/');
    }

    private function again(Request $request, string $token, string $problem): BaseResponse
    {
        $page = $this->links->page($token);

        return $page === null ? $this->notFound($request) : $this->render($request, $page, $token, $problem);
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    private function render(Request $request, MerchantPaymentLinkPage $page, ?string $token = null, ?string $problem = null): Response
    {
        if ($page->state === 'revoked') {
            // ADR 0007: revoked and unknown cannot be told apart — no
            // existence oracle for whoever holds a withdrawn address.
            return $this->notFound($request);
        }

        $locale = $this->locale($request);

        return response()->view('pay.link', [
            'locale' => $locale,
            'state' => $page->state,
            'merchantName' => $page->merchantName,
            'amount' => MoneyDisplay::format($page->amount, $locale),
            'purpose' => __('pay.purposes.'.$page->purpose->value, [], $locale),
            'description' => $page->description,
            'mandateText' => $page->state === 'open' ? $page->mandateText : null,
            'mandateDailyLimit' => $page->state === 'open' && $page->mandateText !== null && $page->mandateChargesPerDay !== null
                ? Str::ucfirst(trans_choice('pay.mandate_daily_limit', $page->mandateChargesPerDay, ['count' => $page->mandateChargesPerDay], $locale)).'.'
                : null,
            'testMode' => ! $page->livemode,
            // V6b: the guest's own saved cards, beside the text they would agree to.
            'cardAction' => $token === null ? null : '/m/pay/'.$token.'/card',
            'cards' => array_map(fn ($card): array => [
                'id' => $card->id,
                'label' => $card->expMonth === null || $card->expYear === null
                    ? __('pay.card_label_no_expiry', ['brand' => Str::ucfirst($card->brand->value), 'last4' => $card->lastFour], $locale)
                    : __('pay.card_label', ['brand' => Str::ucfirst($card->brand->value), 'last4' => $card->lastFour, 'expiry' => sprintf('%02d/%d', $card->expMonth, $card->expYear)], $locale),
            ], $page->state === 'open' && $token !== null ? $page->savedCards : []),
            'mandateDigest' => $page->mandateDigest,
            // One per render: the guest's submit of THIS page is one payment.
            'attempt' => (string) Str::uuid(),
            'cardError' => $problem === null ? null : __('pay.card_errors.'.$problem, [], $locale),
        ], $problem === null ? (self::STATUS[$page->state] ?? 200) : 422)->withHeaders($this->headers($locale));
    }

    private function message(Request $request, string $state, int $status): Response
    {
        $locale = $this->locale($request);

        return response()->view('pay.message', ['locale' => $locale, 'state' => $state], $status)
            ->withHeaders($this->headers($locale));
    }

    private function notFound(Request $request): Response
    {
        return $this->message($request, 'not_found', 404);
    }

    /**
     * Only the address exactly as ventPay hands it out (re-review 1): a
     * percent-encoded or `/index.php`-prefixed form would reach the page
     * while slipping past the access-log redaction.
     */
    private function canonical(Request $request, string $token, string $suffix = ''): bool
    {
        return strtok($request->getRequestUri(), '?') === '/m/pay/'.$token.$suffix;
    }

    private function locale(Request $request): string
    {
        /** @var list<string> $supported */
        $supported = $this->config->get('ventpay.locales.supported', ['en']);

        return (string) ($request->getPreferredLanguage($supported) ?? $supported[0]);
    }

    /**
     * ADR 0007 and 0012 14. (h): never framed, never indexed, never cached,
     * no referrer to carry the token anywhere; the form may lead only here
     * and to the provider's hosted page (`form-action` follows redirects).
     *
     * @return array<string, string>
     */
    private function headers(string $locale): array
    {
        $formAction = trim((string) $this->config->get('ventpay.connect.pay_page_form_action', ''));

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
