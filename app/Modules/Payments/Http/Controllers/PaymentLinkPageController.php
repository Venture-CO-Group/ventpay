<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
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

        return $page === null ? $this->notFound($request) : $this->render($request, $page);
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
            return $this->render($request, $opening->page);
        }

        return redirect()->away($opening->redirectUrl, 303)->withHeaders($this->headers($this->locale($request)));
    }

    /** Where the provider's page sends the guest back: no token in it. */
    public function done(Request $request): BaseResponse
    {
        return $this->message($request, 'done', 200);
    }

    public function canceled(Request $request): BaseResponse
    {
        return $this->message($request, 'canceled', 200);
    }

    private function render(Request $request, MerchantPaymentLinkPage $page): Response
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
        ], self::STATUS[$page->state] ?? 200)->withHeaders($this->headers($locale));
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
    private function canonical(Request $request, string $token): bool
    {
        return strtok($request->getRequestUri(), '?') === '/m/pay/'.$token;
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
