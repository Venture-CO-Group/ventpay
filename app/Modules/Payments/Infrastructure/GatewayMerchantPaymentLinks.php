<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantPlatformCards;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardClone;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardNotOffered;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardPending;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardRequest;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\RequestKeyReused;
use App\Modules\Payments\Domain\PaymentLink\IssuedMerchantPaymentLink;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkCardChoice;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkCardOutcome;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkDraft;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkExhausted;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkNotFound;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkNotOpen;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkOpening;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkPage;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkStatus;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkView;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LengthException;
use Throwable;

/**
 * Payment links (Connect V4c): see the contract. The token is 32 random
 * bytes, URL-safe; only its SHA-256 is kept, in `public_link_routes`, which
 * is how a request with nothing but the token finds its tenant (ADR 0007).
 */
final class GatewayMerchantPaymentLinks implements MerchantPaymentLinks
{
    private const KIND = 'merchant_payment_link';

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly MerchantCheckouts $checkouts,
        private readonly Merchants $merchants,
        private readonly GatewayFactory $gateways,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly Repository $config,
        private readonly PublicLinkRoutes $routes,
        private readonly MerchantPlatformCards $cards,
        private readonly MerchantCharges $charges,
        private readonly MerchantPayments $payments,
    ) {}

    public function create(MerchantPaymentLinkDraft $draft): IssuedMerchantPaymentLink
    {
        // The same checks a payment opens with, before anything is written.
        $this->checkouts->assertCanStart($draft->merchantId);

        if ($draft->requestKey !== null && ($existing = $this->byRequestKey($draft->requestKey, $draft->requestHash)) !== null) {
            return new IssuedMerchantPaymentLink($existing, null);
        }

        $id = (string) Str::uuid();
        $token = OpaqueToken::generate();
        $now = Carbon::now();
        $offer = $draft->mandateOffer;

        try {
            $this->database->connection()->transaction(function () use ($id, $token, $draft, $offer, $now): void {
                $this->table('merchant_payment_links')->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'merchant_id' => $draft->merchantId,
                    'customer_id' => $draft->customerId,
                    'purpose' => $draft->purpose->value,
                    'amount_minor' => $draft->amount->amountMinor,
                    'currency' => $draft->amount->currency->code,
                    'description' => $draft->description,
                    'external_ref' => $draft->externalRef,
                    'save_for' => $offer === null ? null : 'off_session',
                    'mandate_text_version' => $offer?->textVersion,
                    'mandate_text' => $offer?->text,
                    'mandate_purposes' => $offer === null ? null : json_encode($offer->purposeValues(), JSON_THROW_ON_ERROR),
                    'mandate_max_amount_minor' => $offer?->maxAmount->amountMinor,
                    'mandate_max_charges_per_day' => $offer === null ? MandateOffer::DEFAULT_CHARGES_PER_DAY : $offer->maxChargesPerDay,
                    'offer_saved_cards' => $draft->offerSavedCards,
                    'status' => MerchantPaymentLinkStatus::Open->value,
                    'openings' => 0,
                    'expires_at' => $draft->expiresAt,
                    'request_key' => $draft->requestKey,
                    'request_hash' => $draft->requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->routes->register(self::KIND, $token, $id, $draft->expiresAt);

                // Amount and purpose; no token, no guest reference.
                $this->audit->record(
                    action: 'merchant_payment_link.created',
                    resourceType: 'merchant_payment_link',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: [
                        'merchant_id' => $draft->merchantId,
                        'purpose' => $draft->purpose->value,
                        'amount_minor' => $draft->amount->amountMinor,
                        'currency' => $draft->amount->currency->code,
                        'expires_at' => Carbon::instance($draft->expiresAt)->toIso8601ZuluString(),
                        'mandate_offered' => $offer !== null,
                        'saved_cards_offered' => $draft->offerSavedCards,
                    ],
                );
            });
        } catch (UniqueConstraintViolationException $race) {
            $existing = $draft->requestKey === null ? null : $this->byRequestKey($draft->requestKey, $draft->requestHash);

            if ($existing === null) {
                throw $race;
            }

            return new IssuedMerchantPaymentLink($existing, null);
        }

        return new IssuedMerchantPaymentLink(
            $this->view($this->table('merchant_payment_links')->where('id', $id)->first() ?? throw MerchantPaymentLinkNotFound::make()),
            rtrim((string) $this->config->get('app.url'), '/').'/m/pay/'.$token->value,
        );
    }

    public function revoke(string $linkId): MerchantPaymentLinkView
    {
        $row = Str::isUuid($linkId) ? $this->table('merchant_payment_links')->where('id', $linkId)->first(['merchant_id']) : null;

        // A link of a merchant this caller cannot see is no link at all.
        if ($row === null || $this->merchants->find((string) $row->merchant_id) === null) {
            throw MerchantPaymentLinkNotFound::make();
        }

        $this->database->connection()->transaction(function () use ($linkId): void {
            $link = $this->locked($linkId);
            $stored = MerchantPaymentLinkStatus::from((string) $link->status);

            // An expired link still `open` in storage may hold a live hosted
            // page (its own lifetime runs a little past the link's): revoking
            // ends it, rather than refusing (review SHOULD 3).
            if ($stored !== MerchantPaymentLinkStatus::Open) {
                throw MerchantPaymentLinkNotOpen::in($stored);
            }

            // The live hosted page first: a revoked link takes no money.
            if ($this->endCurrent($link) !== null) {
                throw MerchantPaymentLinkNotOpen::processing();
            }

            $now = Carbon::now();
            $this->table('merchant_payment_links')->where('id', $linkId)->update([
                'status' => MerchantPaymentLinkStatus::Revoked->value,
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'merchant_payment_link.revoked',
                resourceType: 'merchant_payment_link',
                resourceId: $linkId,
                actor: $this->actors->actor(),
                changes: ['from' => 'open', 'to' => 'revoked'],
            );
        });

        return $this->view($this->table('merchant_payment_links')->where('id', $linkId)->first() ?? throw MerchantPaymentLinkNotFound::make());
    }

    public function page(string $token): ?MerchantPaymentLinkPage
    {
        return $this->onLink($token, function (string $linkId): ?MerchantPaymentLinkPage {
            $link = $this->table('merchant_payment_links')->where('id', $linkId)->first();

            return $link === null ? null : $this->pageOf($link, $this->status($link)->value);
        });
    }

    public function open(string $token, bool $acceptMandate, string $locale = 'en'): ?MerchantPaymentLinkOpening
    {
        return $this->onLink($token, function (string $linkId) use ($acceptMandate, $locale): ?MerchantPaymentLinkOpening {
            $failure = null;

            $opening = $this->database->connection()->transaction(function () use ($linkId, $acceptMandate, $locale, &$failure): ?MerchantPaymentLinkOpening {
                // ADR 0012 14. (e): one opening at a time, and the same lock
                // a payment takes to mark the link paid.
                $link = $this->table('merchant_payment_links')->where('id', $linkId)->lockForUpdate()->first();

                if ($link === null) {
                    return null;
                }

                $status = $this->status($link);

                if ($status !== MerchantPaymentLinkStatus::Open) {
                    return new MerchantPaymentLinkOpening(null, $this->pageOf($link, $status->value));
                }

                // A ceiling on what one forwarded address can open at the
                // provider (review SHOULD 2); the live page, if any, stays.
                if ((int) $link->openings >= (int) $this->config->get('ventpay.connect.payment_link_max_openings', 20)) {
                    throw MerchantPaymentLinkExhausted::make();
                }

                // A hosted page the guest already paid on: no second one.
                if ($this->endCurrent($link) !== null) {
                    return new MerchantPaymentLinkOpening(null, $this->pageOf($link, 'processing'));
                }

                $offer = $acceptMandate ? $this->offerOf($link) : null;
                $merchantName = $this->merchantName((string) $link->merchant_id);

                try {
                    $started = $this->checkouts->start(new MerchantCheckoutStart(
                        merchantId: (string) $link->merchant_id,
                        customerId: (string) $link->customer_id,
                        purpose: MerchantPaymentPurpose::from((string) $link->purpose),
                        amount: $this->amountOf($link),
                        description: (string) ($link->description ?? $merchantName),
                        // The token never leaves in a return address: the
                        // provider's page and its referrers never see it.
                        successUrl: $this->pageUrl('done'),
                        cancelUrl: $this->pageUrl('canceled'),
                        externalRef: $link->external_ref === null ? null : (string) $link->external_ref,
                        mandateOffer: $offer,
                        paymentLinkId: $linkId,
                        mandateAcceptedAt: $offer === null ? null : new DateTimeImmutable,
                        expiresAt: $this->checkoutExpiry($link),
                        mandateCheckoutText: $offer === null || mb_strlen($offer->text) <= MandateOffer::TEXT_LIMIT
                            ? null
                            // Review B1 (b): the hosted page cannot show this
                            // text; it shows — and must echo — a sentence
                            // naming the merchant and the version accepted.
                            : $this->checkoutSentence($offer, $merchantName, $locale),
                    ));
                } catch (Throwable $failed) {
                    // `start()` has already ended the payment it recorded; the
                    // link keeps no live page, and the row stays committed.
                    $failure = $failed;
                    $this->table('merchant_payment_links')->where('id', $linkId)->update(['current_payment_id' => null, 'updated_at' => Carbon::now()]);

                    return null;
                }

                $this->table('merchant_payment_links')->where('id', $linkId)->update([
                    'current_payment_id' => $started->payment->id,
                    'openings' => (int) $link->openings + 1,
                    'updated_at' => Carbon::now(),
                ]);

                return new MerchantPaymentLinkOpening($started->redirectUrl, $this->pageOf($link, 'open'));
            });

            if ($failure !== null) {
                throw $failure;
            }

            return $opening;
        });
    }

    public function payWithSavedCard(string $token, MerchantPaymentLinkCardChoice $choice, string $locale = 'en'): ?MerchantPaymentLinkCardOutcome
    {
        return $this->onLink($token, function (string $linkId) use ($choice): ?MerchantPaymentLinkCardOutcome {
            $link = $this->table('merchant_payment_links')->where('id', $linkId)->first();

            if ($link === null) {
                return null;
            }

            // The same attempt again — a double submit — is what it already made,
            // even on a link it has since paid.
            $requestKey = hash('sha256', "merchant-payment-link:{$linkId}:saved-card:{$choice->attempt}");
            $existing = Str::isUuid($choice->attempt) ? $this->payments->findByRequestKey($requestKey) : null;

            if ($existing !== null) {
                return $this->repeated($link, $existing->id, $existing->status, $choice->cardId);
            }

            $status = $this->status($link);

            if ($status !== MerchantPaymentLinkStatus::Open) {
                return new MerchantPaymentLinkCardOutcome(null, $this->pageOf($link, $status->value));
            }

            $page = $this->pageOf($link, 'open');
            $offer = $this->offerOf($link);

            // Only where the consumer asked for it and a mandate is offered.
            if (! (bool) $link->offer_saved_cards || $offer === null || ! Str::isUuid($choice->attempt)) {
                return new MerchantPaymentLinkCardOutcome(null, $page, 'card_not_available');
            }

            // The guest agreed to THIS text: the digest of what the page showed
            // is the echo, as the hosted page's own echo is (V4a).
            if (! $choice->acceptMandate || ! hash_equals($this->digestOf($offer), $choice->mandateDigest)) {
                return new MerchantPaymentLinkCardOutcome(null, $page, 'mandate_not_accepted');
            }

            if ((int) $link->openings >= (int) $this->config->get('ventpay.connect.payment_link_max_openings', 20)) {
                throw MerchantPaymentLinkExhausted::make();
            }

            $this->checkouts->assertCanStart((string) $link->merchant_id);

            try {
                $clone = $this->cards->clone(new PlatformCardRequest(
                    merchantId: (string) $link->merchant_id,
                    customerId: (string) $link->customer_id,
                    platformPaymentMethodId: $choice->cardId,
                    requestKey: $requestKey,
                ));
            } catch (PlatformCardNotOffered) {
                return new MerchantPaymentLinkCardOutcome(null, $page, 'card_not_available');
            } catch (PlatformCardPending) {
                return new MerchantPaymentLinkCardOutcome(null, $this->pageOf($link, 'processing'));
            }

            $started = $this->recordAttempt($linkId, $link, $clone, $offer, $requestKey);

            if ($started instanceof MerchantPaymentLinkCardOutcome) {
                return $started;
            }

            [$paymentId] = $started;

            // The first charge is guest-present, with the customer and
            // `setup_future_usage`: the PROVIDER attaches the card when it succeeds, and the
            // mandate comes into force then (`afterGuestPresent`). A failure, a cancellation
            // or an abandoned challenge detaches the clone and revokes the mandate. ventPay
            // never attaches a card on its own (review BLOCKING).
            try {
                $charged = $this->charges->chargeRecorded($paymentId);
            } catch (GatewayRequestNotSent) {
                throw GatewayCallFailed::unanswered('charge a saved card');
            }

            return $this->outcomeOf($link, $charged->payment->status, $charged->actionUrl);
        });
    }

    /**
     * The mandate, the clone and the payment — written together, under the
     * link's lock, once the provider has cloned the card: a refusal before this
     * leaves nothing of ours. The live hosted page, if there is one, ends first;
     * a guest who got to it first (paid, or paying) keeps their payment and no
     * card is kept.
     *
     * @return array{0: string, 1: string}|MerchantPaymentLinkCardOutcome the payment and card ids
     */
    private function recordAttempt(string $linkId, object $link, PlatformCardClone $clone, MandateOffer $offer, string $requestKey): array|MerchantPaymentLinkCardOutcome
    {
        try {
            return $this->database->connection()->transaction(function () use ($linkId, $link, $clone, $offer, $requestKey): array|MerchantPaymentLinkCardOutcome {
                $locked = $this->locked($linkId);
                $status = $this->status($locked);

                if ($status !== MerchantPaymentLinkStatus::Open) {
                    return new MerchantPaymentLinkCardOutcome(null, $this->pageOf($locked, $status->value));
                }

                if ($this->endCurrent($locked) !== null) {
                    return new MerchantPaymentLinkCardOutcome(null, $this->pageOf($locked, 'processing'));
                }

                $now = new DateTimeImmutable;
                $methodId = $this->cards->keep($clone, $this->offerOf($locked) ?? $offer, $now);

                $paymentId = $this->payments->record(new MerchantPaymentDraft(
                    merchantId: (string) $link->merchant_id,
                    customerId: (string) $link->customer_id,
                    purpose: MerchantPaymentPurpose::from((string) $link->purpose),
                    amount: $this->amountOf($link),
                    // HUMAN-QUEUE #153: zero until the fee has an approved ledger line.
                    feeSchedule: PlatformFeeSchedule::none($this->amountOf($link)->currency),
                    provider: (string) $this->table('merchant_gateway_accounts')->where('merchant_id', $link->merchant_id)->value('provider'),
                    // The intent path (the sweeper and the events settle it), said
                    // truthfully to `/v1` through `guestPresent`.
                    offSession: true,
                    paymentMethodId: $methodId,
                    externalRef: $link->external_ref === null ? null : (string) $link->external_ref,
                    description: (string) ($link->description ?? $this->merchantName((string) $link->merchant_id)),
                    successUrl: $this->pageUrl('done'),
                    cancelUrl: $this->pageUrl('canceled'),
                    initialStatus: MerchantPaymentStatus::Processing,
                    accountReference: (string) $this->table('merchant_gateway_accounts')->where('merchant_id', $link->merchant_id)->value('account_reference'),
                    requestKey: $requestKey,
                    paymentLinkId: $linkId,
                    guestPresent: true,
                ));

                $this->table('merchant_payment_links')->where('id', $linkId)->update([
                    'current_payment_id' => $paymentId,
                    'openings' => (int) $locked->openings + 1,
                    'updated_at' => Carbon::now(),
                ]);

                return [$paymentId, $methodId];
            });
        } catch (PlatformCardPending) {
            return new MerchantPaymentLinkCardOutcome(null, $this->pageOf($link, 'processing'));
        } catch (UniqueConstraintViolationException $race) {
            // The same attempt, sent twice at once: the first one's payment.
            $existing = $this->payments->findByRequestKey($requestKey);

            if ($existing === null) {
                throw $race;
            }

            return $this->repeated($link, $existing->id, $existing->status, $clone->platformPaymentMethodId);
        }
    }

    /**
     * The same attempt again (a double submit, a reload of the POST): what the
     * first one made, never a second charge — unless it was for another card,
     * which is a reused key.
     */
    private function repeated(object $link, string $paymentId, MerchantPaymentStatus $status, string $cardId): MerchantPaymentLinkCardOutcome
    {
        $from = $this->table('merchant_payments as p')
            ->join('merchant_payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->where('p.id', $paymentId)->value('m.cloned_from_payment_method_id');

        if ($from !== $cardId) {
            throw RequestKeyReused::make();
        }

        return $this->outcomeOf($link, $status, null);
    }

    private function outcomeOf(object $link, MerchantPaymentStatus $status, ?string $actionUrl): MerchantPaymentLinkCardOutcome
    {
        if ($actionUrl !== null) {
            // The issuer wants the guest: ventPay's own link to a new hosted page.
            return new MerchantPaymentLinkCardOutcome($actionUrl, $this->pageOf($link, 'open'));
        }

        return match ($status) {
            MerchantPaymentStatus::Failed, MerchantPaymentStatus::Canceled, MerchantPaymentStatus::Expired => new MerchantPaymentLinkCardOutcome(null, $this->pageOf($link, 'open'), 'card_declined'),
            // Relative: the browser keeps to the origin it is on.
            default => new MerchantPaymentLinkCardOutcome('/m/pay/done', $this->pageOf($link, 'processing')),
        };
    }

    private function digestOf(MandateOffer $offer): string
    {
        return hash('sha256', $offer->textVersion."\n".$offer->text);
    }

    /**
     * Ends the link's live hosted page, if it has one. `null` when nothing
     * live is left; otherwise the state the guest got to first (paid or
     * processing) — and then nothing new may open. A page that could not be
     * ended stops here: no answer is not a permission.
     */
    private function endCurrent(object $link): ?MerchantCheckoutState
    {
        if ($link->current_payment_id === null) {
            return null;
        }

        $current = $this->table('merchant_payments')->where('id', $link->current_payment_id)
            ->first(['id', 'status', 'provider', 'checkout_reference', 'account_reference']);

        if ($current === null) {
            return null;
        }

        $status = MerchantPaymentStatus::from((string) $current->status);

        if ($status === MerchantPaymentStatus::Processing || $status === MerchantPaymentStatus::Succeeded || $status->isRefundState()) {
            return MerchantCheckoutState::Processing;
        }

        if (($status !== MerchantPaymentStatus::RequiresPaymentMethod && $status !== MerchantPaymentStatus::RequiresAction)
            || $current->checkout_reference === null || $current->account_reference === null) {
            return null;
        }

        $after = $this->gatewayFor((string) $current->provider)->expireMerchantCheckout(
            (string) $current->account_reference,
            (string) $current->checkout_reference,
            // Per attempt (review SHOULD 1): a stored answer of a failed try
            // must not stand in for the next one for a whole day.
            "merchant-payment:{$current->id}:checkout-expire:".Str::uuid(),
        );

        return match ($after) {
            // The payment itself moves when the provider's event says so,
            // read back like any other (4th prohibition): a page that was
            // paid after all is then still recorded as paid.
            MerchantCheckoutState::Expired, MerchantCheckoutState::Failed => null,
            MerchantCheckoutState::Open => throw GatewayCallFailed::because('expire a merchant checkout', GatewayFailure::TemporarilyUnavailable),
            MerchantCheckoutState::Paid, MerchantCheckoutState::Processing => MerchantCheckoutState::Processing,
        };
    }

    public function forgetCustomer(string $customerId): void
    {
        $now = Carbon::now();
        $links = $this->table('merchant_payment_links')->where('customer_id', $customerId)->pluck('id')->all();

        $this->table('merchant_payment_links')->whereIn('id', $links)
            ->update(['description' => null, 'external_ref' => null, 'updated_at' => $now]);
        // The text each opening copied onto its payment. The provider's own
        // copy (the hosted page's line item) is not ours to erase.
        $this->table('merchant_payments')->whereIn('payment_link_id', $links)
            ->update(['description' => null, 'updated_at' => $now]);
    }

    /**
     * Review B1 (b), re-review 2: what the hosted page shows beside its
     * button in place of a text too long for it — the merchant, the purposes,
     * the cap, the daily limit (#161) and the version, so a guest who arrives there by a forwarded
     * address still reads what they agree to. In the language of the opening
     * request (`Accept-Language`): ventPay stores no locale for a link or a
     * merchant.
     */
    private function checkoutSentence(MandateOffer $offer, string $merchantName, string $locale): string
    {
        $purposes = array_map(
            fn (string $purpose): string => (string) trans('pay.purposes.'.$purpose, [], $locale),
            $offer->purposeValues(),
        );

        $sentence = (string) trans('pay.mandate_checkout', [
            'merchant' => $merchantName,
            'purposes' => implode(', ', $purposes),
            'cap' => MoneyDisplay::format($offer->maxAmount, $locale),
            'version' => $offer->textVersion,
            'per_day' => trans_choice('pay.mandate_daily_limit', $offer->maxChargesPerDay, ['count' => $offer->maxChargesPerDay], $locale),
        ], $locale);

        if (mb_strlen($sentence) > MandateOffer::TEXT_LIMIT) {
            throw new LengthException('The checkout consent sentence is longer than the hosted page shows.');
        }

        return $sentence;
    }

    /**
     * The hosted page lives no longer than the link, nor than a day, nor less
     * than the provider's floor of half an hour (review SHOULD 3).
     */
    private function checkoutExpiry(object $link): DateTimeImmutable
    {
        $now = CarbonImmutable::now();
        $until = CarbonImmutable::parse((string) $link->expires_at)->min($now->addDay());

        // 32, not 30: the provider's floor is measured on its clock, at its
        // receipt — two minutes of margin for skew and transit (re-review 3).
        return $until->max($now->addMinutes(32))->toDateTimeImmutable();
    }

    /**
     * Resolves a token to its link, inside the link's tenant and world.
     *
     * @template T
     *
     * @param  callable(string): T  $run
     * @return T|null
     */
    private function onLink(string $token, callable $run): mixed
    {
        $route = $this->routes->resolve(self::KIND, $token);

        if ($route === null) {
            return null;
        }

        return $this->tenants->runFor($route->tenantId, fn () => $run($route->resourceId), $route->mode);
    }

    private function byRequestKey(string $requestKey, ?string $requestHash): ?MerchantPaymentLinkView
    {
        $row = $this->table('merchant_payment_links')->where('request_key', $requestKey)->first();

        if ($row !== null && $row->request_hash !== $requestHash) {
            throw RequestKeyReused::make();
        }

        return $row === null ? null : $this->view($row);
    }

    private function locked(string $id): object
    {
        return $this->table('merchant_payment_links')->where('id', $id)->lockForUpdate()->first() ?? throw MerchantPaymentLinkNotFound::make();
    }

    /** An open link past its time is expired, whether or not it was written. */
    private function status(object $link): MerchantPaymentLinkStatus
    {
        $status = MerchantPaymentLinkStatus::from((string) $link->status);

        return $status === MerchantPaymentLinkStatus::Open && Carbon::parse((string) $link->expires_at)->isPast()
            ? MerchantPaymentLinkStatus::Expired
            : $status;
    }

    private function view(object $link): MerchantPaymentLinkView
    {
        return new MerchantPaymentLinkView(
            id: (string) $link->id,
            merchantId: (string) $link->merchant_id,
            status: $this->status($link),
            amount: $this->amountOf($link),
            purpose: MerchantPaymentPurpose::from((string) $link->purpose),
            merchantPaymentId: $link->merchant_payment_id === null ? null : (string) $link->merchant_payment_id,
            expiresAt: Carbon::parse((string) $link->expires_at)->toDateTimeImmutable(),
        );
    }

    private function pageOf(object $link, string $state): MerchantPaymentLinkPage
    {
        $offer = $state === 'open' && (bool) $link->offer_saved_cards ? $this->offerOf($link) : null;

        return new MerchantPaymentLinkPage(
            state: $state,
            merchantName: $this->merchantName((string) $link->merchant_id),
            amount: $this->amountOf($link),
            purpose: MerchantPaymentPurpose::from((string) $link->purpose),
            description: $link->description === null ? null : (string) $link->description,
            mandateText: $link->mandate_text === null ? null : (string) $link->mandate_text,
            livemode: (bool) $link->livemode,
            mandateChargesPerDay: $link->mandate_text === null ? null : (int) $link->mandate_max_charges_per_day,
            // The guest's own platform cards, beside the text they would agree to.
            savedCards: $offer === null ? [] : $this->cards->choicesFor((string) $link->merchant_id, (string) $link->customer_id),
            mandateDigest: $offer === null ? null : $this->digestOf($offer),
        );
    }

    private function offerOf(object $link): ?MandateOffer
    {
        if ($link->save_for === null) {
            return null;
        }

        /** @var list<string> $purposes */
        $purposes = json_decode((string) $link->mandate_purposes, true, 4, JSON_THROW_ON_ERROR);

        return new MandateOffer(
            textVersion: (string) $link->mandate_text_version,
            text: (string) $link->mandate_text,
            purposes: array_map(fn (string $p): MerchantPaymentPurpose => MerchantPaymentPurpose::from($p), $purposes),
            maxAmount: Money::of((int) $link->mandate_max_amount_minor, $this->currencies->get((string) $link->currency)),
            maxChargesPerDay: (int) $link->mandate_max_charges_per_day,
        );
    }

    private function amountOf(object $link): Money
    {
        return Money::of((int) $link->amount_minor, $this->currencies->get((string) $link->currency));
    }

    /** The merchant's public name — the one thing about them the page shows. */
    private function merchantName(string $merchantId): string
    {
        return (string) $this->table('merchants')->where('id', $merchantId)->value('display_name');
    }

    private function pageUrl(string $which): string
    {
        return rtrim((string) $this->config->get('app.url'), '/').'/m/pay/'.$which;
    }

    private function gatewayFor(string $provider): ConnectGateway
    {
        $gateway = $this->gateways->make($provider);

        if (! $gateway instanceof ConnectGateway) {
            throw GatewayCallFailed::because('expire a merchant checkout', GatewayFailure::RequestRejected);
        }

        return $gateway;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
