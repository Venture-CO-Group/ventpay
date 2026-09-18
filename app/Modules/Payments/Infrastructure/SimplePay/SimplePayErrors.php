<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;

/**
 * The provider's numeric codes, mapped to the core's own vocabulary.
 *
 * The mapping exists so that no provider code reaches anything above the
 * adapter — the seventh prohibition — and so that the dunning ladder can act:
 * the difference between "insufficient funds" (try again after payday) and
 * "stolen card" (zero retries, detach the method now) is the difference between
 * collecting and helping a fraud.
 *
 * WHAT AN UNKNOWN CODE MEANS. It maps to `Unknown`, which the ladder treats as
 * retryable-but-unexplained — not to `Declined`, which would be a guess with a
 * customer's money attached, and not to a hard failure, which would strand a
 * payment that a retry would have collected. A code we have not been taught is
 * a gap in this table, and the honest answer names it as such.
 */
final class SimplePayErrors
{
    /**
     * The provider's documented codes.
     *
     * NOT VERIFIED AGAINST THE LIVE DOCUMENTATION — HUMAN-QUEUE #61. The
     * shapes are from the integration guide as understood when this adapter
     * was written; a wrong mapping here is not a crash but a wrong DECISION,
     * so the gate is on the live switch rather than on the code.
     *
     * @var array<int, GatewayFailure>
     */
    private const CODES = [
        // A refusal the card's own issuer stated.
        2063 => GatewayFailure::Declined,
        2064 => GatewayFailure::InsufficientFunds,
        2065 => GatewayFailure::CardUnusable,
        2066 => GatewayFailure::CardDetailsWrong,
        2067 => GatewayFailure::IssuerBlocked,
        // Strong customer authentication was not completed.
        2068 => GatewayFailure::AuthenticationRequired,
        // The provider's own gate: a malformed or unauthorised request. Not a
        // card problem, and retrying the same bytes will not help.
        2003 => GatewayFailure::RequestRejected,
        2004 => GatewayFailure::RequestRejected,
        2007 => GatewayFailure::RequestRejected,
        // The provider is out, or throttling. Waiting is the answer.
        2019 => GatewayFailure::TemporarilyUnavailable,
        5000 => GatewayFailure::TemporarilyUnavailable,
        5010 => GatewayFailure::TemporarilyUnavailable,
    ];

    /**
     * @param  list<mixed>  $codes
     */
    public static function map(array $codes): GatewayFailure
    {
        foreach ($codes as $code) {
            if (! is_int($code) && ! (is_string($code) && ctype_digit($code))) {
                continue;
            }

            $mapped = self::CODES[(int) $code] ?? GatewayFailure::Unknown;

            // The FIRST code that is not `Unknown` decides. The provider sends
            // a list, and a specific reason next to a generic one is still the
            // specific reason — taking the last would let a trailing generic
            // code erase "stolen card", which is the one answer that must not
            // be softened.
            if ($mapped !== GatewayFailure::Unknown) {
                return $mapped;
            }
        }

        // Nothing named, or nothing we have been taught. Unknown, which the
        // ladder treats as retryable-but-unexplained — a code we do not know
        // is a gap in the table above, and the honest answer says so rather
        // than guessing at `Declined` with a customer's money attached.
        return GatewayFailure::Unknown;
    }
}
