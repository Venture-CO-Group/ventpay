<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * ventPay's own, closed list of what a merchant still has to hand in (ADR
 * 0012, OpenAPI `RequirementCode`). The adapter maps the provider's codes onto
 * it; a code it does not know becomes `other`, never the provider's string —
 * that would put the provider's vocabulary into `/v1` (7th prohibition).
 */
enum RequirementCode: string
{
    case BusinessDetails = 'business_details';
    case BusinessAddress = 'business_address';
    case BusinessTaxId = 'business_tax_id';
    case BusinessRegistration = 'business_registration';
    case RepresentativeIdentity = 'representative_identity';
    case RepresentativeIdentityDocument = 'representative_identity_document';
    case RepresentativeAddress = 'representative_address';
    case RepresentativeContact = 'representative_contact';
    case Owners = 'owners';
    case Directors = 'directors';
    case Executives = 'executives';
    case BankAccount = 'bank_account';
    case TermsAcceptance = 'terms_acceptance';
    case Industry = 'industry';
    case WebsiteOrDescription = 'website_or_description';
    case SupportContact = 'support_contact';
    case VerificationDocument = 'verification_document';
    case Other = 'other';
}
