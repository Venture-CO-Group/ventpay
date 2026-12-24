<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/**
 * Why a customer cancelled — the closed list of ADR 0009, held again by a
 * CHECK on `cancellation_requests.reason_code`. Always optional: no flow may
 * make a customer pick one to be allowed to leave.
 */
enum CancellationReason: string
{
    case TooExpensive = 'too_expensive';
    case NotUsing = 'not_using';
    case MissingFeatures = 'missing_features';
    case SwitchingService = 'switching_service';
    case TechnicalIssues = 'technical_issues';
    case TemporaryPause = 'temporary_pause';
    case Other = 'other';
}
