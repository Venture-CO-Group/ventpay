<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Modules\Subscriptions\Domain\Cancellation\CancellationChannel;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationPage;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferDescription;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferUnavailable;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * `/p/cancel/{token}` (M7.5, ADR 0009, ADR 0007): the customer's hosted
 * cancellation page. Outside every middleware group — no session, no cookie,
 * no CSRF token: the token is the only credential. Server-rendered, no script
 * (CSP `default-src 'none'`), never framed, never indexed, never cached.
 *
 * Two screens and no more: (1) the cancellation — what ends when, what
 * happens to money, an optional reason, at most one offer — with ONE form
 * whose two buttons, cancel and take the offer, carry the same variant and
 * size; (2) the confirmation. A GET only shows; the POST is the one submit.
 */
final class CancellationPageController
{
    public function __construct(
        private readonly CancellationFlow $flow,
        private readonly Repository $config,
    ) {}

    public function show(Request $request, string $token): Response
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        $page = $this->flow->page($token);

        return $page === null ? $this->message($request, null, 'not_found', 404) : $this->render($request, $page);
    }

    public function submit(Request $request, string $token): Response
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        $action = $request->input('action') === 'accept_offer' ? 'accept_offer' : 'cancel';
        $reason = is_string($request->input('reason_code')) ? CancellationReason::tryFrom($request->input('reason_code')) : null;
        $text = is_string($request->input('reason_text')) ? mb_substr(trim($request->input('reason_text')), 0, CancellationDraft::TEXT_LIMIT) : null;

        try {
            $page = $this->flow->submit($token, $action, new CancellationDraft(CancellationChannel::Hosted, $reason, $text === '' ? null : $text));
        } catch (SaveOfferUnavailable) {
            // Nothing was granted and nothing cancelled: the same screen,
            // without the offer, the cancel button still one click away.
            $page = $this->flow->page($token);

            return $page === null ? $this->message($request, null, 'not_found', 404) : $this->render($request, $page, offerGone: true);
        }

        return $page === null ? $this->message($request, null, 'not_found', 404) : $this->render($request, $page);
    }

    private function render(Request $request, CancellationPage $page, bool $offerGone = false): Response
    {
        $locale = $this->locale($request, $page->locale);

        if (in_array($page->state, ['used', 'expired'], true)) {
            // ADR 0007: used or expired → 410, a friendly page.
            return $this->message($request, $page, $page->state, 410);
        }

        $date = Carbon::instance($page->accessUntil)->setTimezone($page->timezone)->locale($locale)->isoFormat('LL');

        return response()->view($page->state === 'done' ? 'cancel.done' : 'cancel.page', [
            'locale' => $locale,
            'service' => $page->serviceName,
            'plan' => $page->planName,
            'date' => $date,
            // The money sentence: honest about a closing invoice (arrears, usage).
            'closingCharge' => $page->closingCharge->value,
            'paused' => $page->subscriptionState === SubscriptionState::Paused,
            'pastDue' => $page->subscriptionState === SubscriptionState::PastDue,
            'offer' => $page->offer === null ? null : SaveOfferDescription::of($page->offer, $locale),
            'offerGone' => $offerGone,
            'outcome' => $page->outcome?->value,
            'returnUrl' => $page->returnUrl,
            'reasons' => array_map(fn (CancellationReason $r): string => $r->value, CancellationReason::cases()),
            'testMode' => ! $page->livemode,
        ], $offerGone ? 409 : 200)->withHeaders($this->headers($locale));
    }

    private function message(Request $request, ?CancellationPage $page, string $state, int $status): Response
    {
        $locale = $this->locale($request, $page?->locale);

        return response()->view('cancel.message', ['locale' => $locale, 'state' => $state], $status)
            ->withHeaders($this->headers($locale));
    }

    /** Only the address exactly as ventPay hands it out: no encoded form slips past the log redaction. */
    private function canonical(Request $request, string $token): bool
    {
        return strtok($request->getRequestUri(), '?') === '/p/cancel/'.$token;
    }

    /** The session's language when the consumer app named one, else the browser's. */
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
     * carry the token; the form posts only to this page.
     *
     * @return array<string, string>
     */
    private function headers(string $locale): array
    {
        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Language' => $locale,
        ];
    }
}
