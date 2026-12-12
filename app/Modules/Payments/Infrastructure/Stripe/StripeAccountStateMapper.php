<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * A Stripe v1 account object, read into the ventPay vocabulary (ADR 0012 3.2 d).
 *
 * Stripe's requirement strings (`company.address.city`, `person_…verification
 * .document`, `external_account`) never leave this class: the public API and
 * the consuming app see ventPay `RequirementCode`s only (prohibition 7). The
 * mapping is by field family, so a new sub-field of a known family maps
 * without a change; a family nobody mapped becomes `other` and a warning that
 * names the requirement string — never the account.
 *
 * Sources: https://docs.stripe.com/connect/handling-api-verification?accounts-namespace=v1
 * and https://docs.stripe.com/api/accounts/object.
 */
final class StripeAccountStateMapper
{
    /**
     * Requirement strings already warned about in the current read: the same
     * string sits in currently_due, eventually_due and past_due at once.
     *
     * @var array<string, true>
     */
    private array $warned = [];

    /**
     * @param  array<string, mixed>  $account
     */
    public function state(array $account): ConnectedAccountState
    {
        $id = $account['id'] ?? null;

        // The id is written to merchant_gateway_accounts and later into URL
        // paths: held to the same shape StripeConnect accepts.
        if (! is_string($id) || preg_match('/^acct_[A-Za-z0-9]{1,64}\z/', $id) !== 1) {
            throw GatewayCallFailed::unanswered('which account it answered for');
        }

        $this->warned = [];
        $requirements = is_array($account['requirements'] ?? null) ? $account['requirements'] : [];
        $submitted = ($account['details_submitted'] ?? false) === true;
        $disabled = is_string($requirements['disabled_reason'] ?? null) ? $requirements['disabled_reason'] : null;
        $pending = $this->codes($requirements['pending_verification'] ?? []);
        $tos = is_array($account['tos_acceptance'] ?? null) ? $account['tos_acceptance'] : [];
        $external = is_array($account['external_accounts'] ?? null) ? $account['external_accounts'] : [];
        $deadline = $requirements['current_deadline'] ?? null;

        return new ConnectedAccountState(
            reference: $id,
            chargesEnabled: ($account['charges_enabled'] ?? false) === true,
            payoutsEnabled: ($account['payouts_enabled'] ?? false) === true,
            // Something the merchant did, not something ventPay prefilled: the
            // terms accepted, a bank account added, a document under review.
            started: $submitted
                || ($tos['date'] ?? null) !== null
                || (int) ($external['total_count'] ?? 0) > 0
                || $pending !== [],
            submitted: $submitted,
            rejected: $disabled !== null && str_starts_with($disabled, 'rejected.'),
            // A detached account answers a read with an error, not a state; the
            // deauthorization event carries that fact (V3b).
            disconnected: false,
            currentlyDue: $this->codes($requirements['currently_due'] ?? []),
            pastDue: $this->codes($requirements['past_due'] ?? []),
            eventuallyDue: $this->codes($requirements['eventually_due'] ?? []),
            pendingVerification: $pending,
            disabledReason: $this->disabledReason($disabled),
            currentDeadline: is_int($deadline) ? Carbon::createFromTimestamp($deadline) : null,
        );
    }

    /**
     * @return list<RequirementCode>
     */
    private function codes(mixed $requirements): array
    {
        if (! is_array($requirements)) {
            return [];
        }

        $codes = [];

        foreach ($requirements as $requirement) {
            if (! is_string($requirement)) {
                continue;
            }

            $code = $this->code($requirement);

            if (! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function code(string $requirement): RequirementCode
    {
        // `person_1Abc…` is a person already on the account. Its sub-field says
        // what is missing; WHICH role the person holds (representative, owner,
        // director) is not in the string, so every person reads as the
        // representative family — the merchant finishes it in Stripe's own
        // component either way, and the code only says what kind of fact.
        $family = preg_replace('/^person_[A-Za-z0-9]+\./', 'representative.', $requirement) ?? $requirement;

        $code = match (true) {
            $family === 'external_account' => RequirementCode::BankAccount,
            str_starts_with($family, 'tos_acceptance.') => RequirementCode::TermsAcceptance,
            $family === 'business_profile.mcc' => RequirementCode::Industry,
            in_array($family, ['business_profile.url', 'business_profile.product_description'], true) => RequirementCode::WebsiteOrDescription,
            str_starts_with($family, 'business_profile.support_') => RequirementCode::SupportContact,
            $family === 'business_profile.name',
            in_array($family, ['company.name', 'company.phone', 'company.structure'], true) => RequirementCode::BusinessDetails,
            str_starts_with($family, 'company.address.') => RequirementCode::BusinessAddress,
            in_array($family, ['company.tax_id', 'company.vat_id'], true) => RequirementCode::BusinessTaxId,
            $family === 'company.registration_number' => RequirementCode::BusinessRegistration,
            str_starts_with($family, 'company.verification.') => RequirementCode::VerificationDocument,
            $family === 'company.owners_provided', str_starts_with($family, 'owners.') => RequirementCode::Owners,
            $family === 'company.directors_provided', str_starts_with($family, 'directors.') => RequirementCode::Directors,
            $family === 'company.executives_provided', str_starts_with($family, 'executives.') => RequirementCode::Executives,
            default => $this->person($family),
        };

        if ($code === RequirementCode::Other && ! isset($this->warned[$requirement])) {
            $this->warned[$requirement] = true;
            // The mapping needs widening (PLAN 5., V3). The requirement string
            // is Stripe's vocabulary, not personal data, and no account id goes
            // with it.
            Log::warning('A Stripe Connect requirement has no ventPay code; it is reported as `other`.', [
                'requirement' => $requirement,
            ]);
        }

        return $code;
    }

    private function person(string $family): RequirementCode
    {
        foreach (['representative.', 'individual.'] as $prefix) {
            if (! str_starts_with($family, $prefix)) {
                continue;
            }

            $field = substr($family, strlen($prefix));

            return match (true) {
                str_starts_with($field, 'verification.') => RequirementCode::RepresentativeIdentityDocument,
                str_starts_with($field, 'address.') => RequirementCode::RepresentativeAddress,
                in_array($field, ['email', 'phone'], true) => RequirementCode::RepresentativeContact,
                default => RequirementCode::RepresentativeIdentity,
            };
        }

        return RequirementCode::Other;
    }

    private function disabledReason(?string $reason): ?DisabledReason
    {
        if ($reason === null) {
            return null;
        }

        return match (true) {
            $reason === 'requirements.past_due' => DisabledReason::RequirementsOverdue,
            $reason === 'requirements.pending_verification' => DisabledReason::VerificationPending,
            $reason === 'under_review' => DisabledReason::UnderReview,
            str_starts_with($reason, 'rejected.') => DisabledReason::Rejected,
            default => $this->unmappedReason($reason),
        };
    }

    private function unmappedReason(string $reason): DisabledReason
    {
        Log::warning('A Stripe Connect disabled_reason has no ventPay code; it is reported as `other`.', [
            'disabled_reason' => $reason,
        ]);

        return DisabledReason::Other;
    }
}
