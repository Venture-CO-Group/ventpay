<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;

/**
 * Stripe's vocabulary for a refusal, translated once.
 *
 * This is the only place in the codebase that knows what `lost_card` means.
 * Dunning decides from {@see GatewayFailure} alone, so adding a provider is
 * adding a mapper rather than another `match` in the retry logic.
 *
 * Unknown codes map to `Unknown`, which is *not* retryable. The other default
 * is tempting — "probably transient, try again" — and it is how a permanently
 * dead card gets charged at every retry for months.
 *
 * HUMAN-QUEUE #21: the code list comes from Stripe's published documentation,
 * not from recorded sandbox traffic, and has to be checked against the live
 * list before PAYMENTS_LIVE.
 */
final class StripeErrorMapper
{
    /**
     * Decline codes, which say more than the error code that carries them.
     *
     * @var array<string, GatewayFailure>
     */
    private const DECLINE_CODES = [
        'insufficient_funds' => GatewayFailure::InsufficientFunds,
        'authentication_required' => GatewayFailure::AuthenticationRequired,
        'lost_card' => GatewayFailure::CardStolen,
        'stolen_card' => GatewayFailure::CardStolen,
        'fraudulent' => GatewayFailure::Fraudulent,
        'merchant_blacklist' => GatewayFailure::Fraudulent,
        'pickup_card' => GatewayFailure::CardUnusable,
        'restricted_card' => GatewayFailure::CardUnusable,
        'revocation_of_authorization' => GatewayFailure::CardUnusable,
        'revocation_of_all_authorizations' => GatewayFailure::CardUnusable,
        'stop_payment_order' => GatewayFailure::CardUnusable,
        'expired_card' => GatewayFailure::CardUnusable,
        'incorrect_cvc' => GatewayFailure::CardDetailsWrong,
        'incorrect_number' => GatewayFailure::CardDetailsWrong,
        'incorrect_zip' => GatewayFailure::CardDetailsWrong,
        'invalid_account' => GatewayFailure::CardDetailsWrong,
        'card_not_supported' => GatewayFailure::CardDetailsWrong,
        'currency_not_supported' => GatewayFailure::RequestRejected,
        'generic_decline' => GatewayFailure::Declined,
        'do_not_honor' => GatewayFailure::Declined,
        // The customer has to speak to their bank; retrying on a schedule
        // cannot change the issuer's rule, and telling them to check their
        // card number sends them round a loop.
        'transaction_not_allowed' => GatewayFailure::IssuerBlocked,
        'call_issuer' => GatewayFailure::IssuerBlocked,
        'not_permitted' => GatewayFailure::IssuerBlocked,
        'service_not_allowed' => GatewayFailure::IssuerBlocked,
        'security_violation' => GatewayFailure::IssuerBlocked,
        // Our request, not the card: an amount the issuer will not take, or a
        // charge we already made. Retrying sends the same request.
        'invalid_amount' => GatewayFailure::RequestRejected,
        'duplicate_transaction' => GatewayFailure::RequestRejected,
        'try_again_later' => GatewayFailure::TemporarilyUnavailable,
        // The issuer asked for the transaction to be re-sent, or throttled it.
        // Mapped as retryable on purpose: read as final they are revenue
        // nobody collects, and the issuer asked for exactly this.
        'approve_with_id' => GatewayFailure::TemporarilyUnavailable,
        'reenter_transaction' => GatewayFailure::TemporarilyUnavailable,
        'card_velocity_exceeded' => GatewayFailure::TemporarilyUnavailable,
        'withdrawal_count_limit_exceeded' => GatewayFailure::TemporarilyUnavailable,
        'processing_error' => GatewayFailure::TemporarilyUnavailable,
        'issuer_not_available' => GatewayFailure::TemporarilyUnavailable,
    ];

    /**
     * Error codes, for the refusals that arrive without a decline code.
     *
     * @var array<string, GatewayFailure>
     */
    private const ERROR_CODES = [
        'authentication_required' => GatewayFailure::AuthenticationRequired,
        'expired_card' => GatewayFailure::CardUnusable,
        'incorrect_cvc' => GatewayFailure::CardDetailsWrong,
        'incorrect_number' => GatewayFailure::CardDetailsWrong,
        'invalid_cvc' => GatewayFailure::CardDetailsWrong,
        'invalid_expiry_month' => GatewayFailure::CardDetailsWrong,
        'invalid_expiry_year' => GatewayFailure::CardDetailsWrong,
        'invalid_number' => GatewayFailure::CardDetailsWrong,
        'rate_limit' => GatewayFailure::TemporarilyUnavailable,
        'lock_timeout' => GatewayFailure::TemporarilyUnavailable,
        'processing_error' => GatewayFailure::TemporarilyUnavailable,
    ];

    /**
     * Error types, the coarsest thing Stripe always sends.
     *
     * @var array<string, GatewayFailure>
     */
    private const ERROR_TYPES = [
        'api_error' => GatewayFailure::TemporarilyUnavailable,
        'api_connection_error' => GatewayFailure::TemporarilyUnavailable,
        'rate_limit_error' => GatewayFailure::TemporarilyUnavailable,
        'invalid_request_error' => GatewayFailure::RequestRejected,
        'authentication_error' => GatewayFailure::RequestRejected,
        'idempotency_error' => GatewayFailure::RequestRejected,
    ];

    public function map(?string $type, ?string $code, ?string $declineCode): GatewayFailure
    {
        // Most specific first. `card_declined` fits every refusal a card can
        // make; the decline code is the half that says whether trying again
        // could ever help.
        if ($declineCode !== null && isset(self::DECLINE_CODES[$declineCode])) {
            return self::DECLINE_CODES[$declineCode];
        }

        if ($code !== null && isset(self::ERROR_CODES[$code])) {
            return self::ERROR_CODES[$code];
        }

        if ($code === 'card_declined' || $type === 'card_error') {
            // A card refusal we have no finer reading of. Not `Declined`:
            // that claims we know the issuer gave no reason, and a decline
            // code we have never seen before is a gap in this table, which is
            // worth reporting rather than absorbing.
            return $declineCode === null && $code === 'card_declined'
                ? GatewayFailure::Declined
                : GatewayFailure::Unknown;
        }

        if ($type !== null && isset(self::ERROR_TYPES[$type])) {
            return self::ERROR_TYPES[$type];
        }

        return GatewayFailure::Unknown;
    }
}
