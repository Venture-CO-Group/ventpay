<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * Why a payment did not go through, in the core's own words.
 *
 * Dunning reads this and nothing else: whether to retry, when, and whether to
 * ask the customer for anything. A provider's own code cannot carry that —
 * Stripe has dozens of decline codes and another provider will have different
 * ones, and a `match` on raw strings spread through the retry logic is how a
 * new provider becomes a project instead of an adapter.
 *
 * The distinction that matters most here is the one between "try again later"
 * and "trying again will fail the same way". Retrying a card with no funds on
 * a schedule is reasonable; retrying a card the issuer has blocked is not, and
 * some issuers treat repeated attempts as evidence of fraud.
 */
enum GatewayFailure: string
{
    /** No money behind the card, today. Worth another attempt later. */
    case InsufficientFunds = 'insufficient_funds';

    /** The issuer said no without saying why. Worth a small number of retries. */
    case Declined = 'declined';

    /** The card is expired or closed. Retrying cannot help. */
    case CardUnusable = 'card_unusable';

    /**
     * The issuer says the card is stolen. Zero retries, and the stored payment
     * method is detached at once — .claude/rules/payments.md. Kept apart from
     * `CardUnusable` because "expired" and "stolen" call for different acts.
     */
    case CardStolen = 'card_stolen';

    /**
     * The issuer says the transaction is fraudulent. Same treatment as a
     * stolen card, and the same reason it is not merged with a plain decline:
     * repeated attempts against a card flagged for fraud are themselves read
     * as fraud.
     */
    case Fraudulent = 'fraudulent';

    /** Wrong number, CVC or postcode. The customer has to correct it. */
    case CardDetailsWrong = 'card_details_wrong';

    /**
     * The issuer forbids this kind of transaction on this card.
     *
     * Kept apart from `CardDetailsWrong` because the instruction to the
     * customer is different: nothing is mistyped, and telling them to check
     * their card number sends them round a loop. They have to speak to their
     * bank, or use another card.
     */
    case IssuerBlocked = 'issuer_blocked';

    /**
     * The bank wants the customer present (SCA). Never retried silently —
     * specifikáció 12.3: a notification is raised so they can confirm
     * on-session.
     */
    case AuthenticationRequired = 'authentication_required';

    /** The provider is rate-limiting or briefly unavailable. Retry with backoff. */
    case TemporarilyUnavailable = 'temporarily_unavailable';

    /** Our request was wrong. A retry sends the same wrong request. */
    case RequestRejected = 'request_rejected';

    /** Something we have no mapping for. Treated as final, and reported. */
    case Unknown = 'unknown';

    /**
     * Whether a scheduled retry has any chance of a different answer.
     *
     * `AuthenticationRequired` is deliberately not retryable even though a
     * later attempt could succeed: it needs the customer, and a silent retry
     * is the fourth thing specifikáció 12.3 forbids.
     */
    public function isRetryable(): bool
    {
        return match ($this) {
            self::InsufficientFunds, self::Declined, self::TemporarilyUnavailable => true,
            self::CardUnusable, self::CardStolen, self::Fraudulent, self::CardDetailsWrong,
            self::IssuerBlocked, self::AuthenticationRequired, self::RequestRejected,
            self::Unknown => false,
        };
    }

    /**
     * Whether the customer has to do something before another attempt.
     */
    public function needsCustomer(): bool
    {
        return match ($this) {
            self::AuthenticationRequired, self::CardDetailsWrong, self::CardUnusable,
            self::CardStolen, self::Fraudulent, self::IssuerBlocked => true,
            self::InsufficientFunds, self::Declined, self::TemporarilyUnavailable,
            self::RequestRejected, self::Unknown => false,
        };
    }

    /**
     * Whether the stored payment method must be detached immediately.
     *
     * .claude/rules/payments.md names this for a stolen card and a fraudulent
     * transaction: zero retries *and* the method removed. Zero retries alone
     * leaves the token on file, ready for the next renewal to try it — which
     * is the retry the rule forbids, arriving a month later.
     */
    public function mustDetach(): bool
    {
        return match ($this) {
            self::CardStolen, self::Fraudulent => true,
            self::InsufficientFunds, self::Declined, self::CardUnusable, self::CardDetailsWrong,
            self::IssuerBlocked, self::AuthenticationRequired, self::TemporarilyUnavailable,
            self::RequestRejected, self::Unknown => false,
        };
    }
}
