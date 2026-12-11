<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * Why a merchant cannot be charged or paid out — ventPay's words, mapped by
 * the adapter from the provider's (ADR 0012 3.4, OpenAPI `DisabledReason`).
 */
enum DisabledReason: string
{
    case RequirementsOverdue = 'requirements_overdue';
    case VerificationPending = 'verification_pending';
    case UnderReview = 'under_review';
    case Rejected = 'rejected';
    case Other = 'other';
}
