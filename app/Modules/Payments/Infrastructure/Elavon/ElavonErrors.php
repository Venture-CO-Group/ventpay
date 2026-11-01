<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;

/**
 * Elavon's failure codes in the core's words — the decision the dunning
 * ladder acts on: insufficient funds waits for payday, a stolen card gets
 * zero retries and the method off.
 *
 * Elavon answers a decline with HTTP 201 and a `declined` transaction whose
 * `failures` list says where it stopped (`declinedByIssuer`) and, after that,
 * why. The FIRST specific code decides; a code this table has not been taught
 * is `Unknown` — retryable but unexplained — never a guessed `Declined`.
 *
 * From the documented decline list (guides, "Declined Transactions"); VERIFY
 * IN SANDBOX which codes a real issuer decline carries (HUMAN-QUEUE #142 c).
 */
final class ElavonErrors
{
    /** @var array<string, GatewayFailure> */
    private const CODES = [
        'insufficientFunds' => GatewayFailure::InsufficientFunds,
        'insufficientFundsOverCreditLimit' => GatewayFailure::InsufficientFunds,
        'exceedsApprovalAmountLimit' => GatewayFailure::InsufficientFunds,
        'exceedsWithdrawalCountLimit' => GatewayFailure::InsufficientFunds,
        'stolenCardPickUp' => GatewayFailure::CardStolen,
        'lostCardPickUp' => GatewayFailure::CardStolen,
        'pickUpCard' => GatewayFailure::CardStolen,
        'highRiskPan' => GatewayFailure::Fraudulent,
        'cardExpired' => GatewayFailure::CardUnusable,
        'closedAccount' => GatewayFailure::CardUnusable,
        'restrictedCard' => GatewayFailure::CardUnusable,
        'cardTypeNotSupported' => GatewayFailure::CardUnusable,
        'cardNotValidForCredentialOnFile' => GatewayFailure::CardUnusable,
        'blockedFirstUse' => GatewayFailure::IssuerBlocked,
        'transactionNotPermittedToIssuerCardholder' => GatewayFailure::IssuerBlocked,
        'referToCardIssuer' => GatewayFailure::IssuerBlocked,
        'invalidCardNumber' => GatewayFailure::CardDetailsWrong,
        'cvvMismatch' => GatewayFailure::CardDetailsWrong,
        'avsPostalCodeMismatch' => GatewayFailure::CardDetailsWrong,
        'avsStreetMismatch' => GatewayFailure::CardDetailsWrong,
        '3dsEnforcedOnEcommerceSales' => GatewayFailure::AuthenticationRequired,
        'maestro3dsRequired' => GatewayFailure::AuthenticationRequired,
        'doNotHonor' => GatewayFailure::Declined,
        'doNotResubmit' => GatewayFailure::Declined,
        'notSuccessful' => GatewayFailure::Declined,
        'limitExceeded' => GatewayFailure::Declined,
        'processorError' => GatewayFailure::TemporarilyUnavailable,
        'malfunction' => GatewayFailure::TemporarilyUnavailable,
        'issuerOrSwitchInactive' => GatewayFailure::TemporarilyUnavailable,
        'timeout' => GatewayFailure::TemporarilyUnavailable,
        'tooManyRequests' => GatewayFailure::TemporarilyUnavailable,
        'internalServerError' => GatewayFailure::TemporarilyUnavailable,
        'badRequest' => GatewayFailure::RequestRejected,
        'fieldValidationFailure' => GatewayFailure::RequestRejected,
        'jsonBindingFailure' => GatewayFailure::RequestRejected,
        'unauthorized' => GatewayFailure::RequestRejected,
        'forbidden' => GatewayFailure::RequestRejected,
        'notFound' => GatewayFailure::RequestRejected,
        'invalidMerchant' => GatewayFailure::RequestRejected,
        'merchantNotActive' => GatewayFailure::RequestRejected,
    ];

    /** Where in the chain it stopped — a category, never the reason. */
    private const CATEGORIES = ['declinedByGateway', 'declinedByProcessor', 'declinedByIssuer'];

    /**
     * @param  mixed  $failures  the `failures` list as decoded
     */
    public static function map(mixed $failures, bool $declined = false): GatewayFailure
    {
        if (! is_array($failures)) {
            return $declined ? GatewayFailure::Declined : GatewayFailure::Unknown;
        }

        $sawCategory = false;

        foreach ($failures as $failure) {
            $code = is_array($failure) && is_string($failure['code'] ?? null) ? $failure['code'] : null;

            if ($code === null) {
                continue;
            }

            if (in_array($code, self::CATEGORIES, true)) {
                $sawCategory = true;

                continue;
            }

            $mapped = self::CODES[$code] ?? null;

            if ($mapped !== null) {
                return $mapped;
            }
        }

        // A decline with only its category: the issuer said no and gave no
        // reason we know. `Declined`, which the ladder retries as such.
        return $sawCategory || $declined ? GatewayFailure::Declined : GatewayFailure::Unknown;
    }

    /**
     * The codes, and nothing else, for a log or an exception message. The
     * descriptions can carry the shopper's details.
     *
     * @return list<string>
     */
    public static function codes(mixed $failures): array
    {
        if (! is_array($failures)) {
            return [];
        }

        $codes = [];

        foreach ($failures as $failure) {
            if (is_array($failure) && is_string($failure['code'] ?? null) && preg_match('/^[A-Za-z0-9]{1,64}$/', $failure['code']) === 1) {
                $codes[] = $failure['code'];
            }
        }

        return $codes;
    }
}
