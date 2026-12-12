<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\RequirementCode;

/*
 * A szolgáltatói fiókállapot → merchant-státusz leképzés minden ága (ADR
 * 0012). Ez dönti el, terhelhetőnek látszik-e a merchant; a Null driver csak
 * a `not_started`-et adja, ezért itt, táblázatból.
 */

function account_state(array $overrides = []): ConnectedAccountState
{
    $values = $overrides + [
        'charges' => false, 'payouts' => false, 'started' => false, 'submitted' => false,
        'rejected' => false, 'disconnected' => false, 'currentlyDue' => [], 'pastDue' => [], 'disabled' => null,
    ];

    return new ConnectedAccountState(
        reference: 'ref',
        chargesEnabled: $values['charges'],
        payoutsEnabled: $values['payouts'],
        started: $values['started'],
        submitted: $values['submitted'],
        rejected: $values['rejected'],
        disconnected: $values['disconnected'],
        currentlyDue: $values['currentlyDue'],
        pastDue: $values['pastDue'],
        eventuallyDue: [],
        pendingVerification: [],
        disabledReason: $values['disabled'],
        currentDeadline: null,
    );
}

it('a fiókállapotot a merchant-státuszra képzi', function (array $state, MerchantStatus $expected) {
    expect(MerchantStatus::of(account_state($state)))->toBe($expected);
})->with([
    'semmi sem történt' => [[], MerchantStatus::NotStarted],
    'elkezdte' => [['started' => true, 'currentlyDue' => [RequirementCode::BankAccount]], MerchantStatus::InProgress],
    'beadta, a szolgáltató ellenőriz' => [['started' => true, 'submitted' => true], MerchantStatus::PendingVerification],
    'beadta, de még van esedékes' => [['started' => true, 'submitted' => true, 'currentlyDue' => [RequirementCode::BankAccount]], MerchantStatus::Restricted],
    'beadta, a szolgáltató ellenőrzést nevez okként' => [['started' => true, 'submitted' => true, 'disabled' => DisabledReason::VerificationPending], MerchantStatus::PendingVerification],
    'ellenőrzés okkal, de még van esedékes' => [['started' => true, 'submitted' => true, 'disabled' => DisabledReason::VerificationPending, 'currentlyDue' => [RequirementCode::BankAccount]], MerchantStatus::Restricted],
    'beadta, letiltva okkal' => [['started' => true, 'submitted' => true, 'disabled' => DisabledReason::UnderReview], MerchantStatus::Restricted],
    'terhelhető és kifizethető' => [['started' => true, 'submitted' => true, 'charges' => true, 'payouts' => true], MerchantStatus::Active],
    'terhelhető, de lejárt követelmény' => [['started' => true, 'submitted' => true, 'charges' => true, 'payouts' => true, 'pastDue' => [RequirementCode::RepresentativeIdentity]], MerchantStatus::Restricted],
    'terhelhető, kifizetés nem' => [['started' => true, 'submitted' => true, 'charges' => true, 'payouts' => false, 'disabled' => DisabledReason::RequirementsOverdue], MerchantStatus::Restricted],
    'elutasítva, akármi más is igaz' => [['started' => true, 'submitted' => true, 'charges' => true, 'payouts' => true, 'rejected' => true], MerchantStatus::Rejected],
    'leválasztva, az elutasítás előtt' => [['rejected' => true, 'disconnected' => true, 'charges' => true, 'payouts' => true], MerchantStatus::Disconnected],
]);

it('csak az elutasított és a leválasztott végleges', function () {
    expect(array_values(array_filter(MerchantStatus::cases(), fn (MerchantStatus $s): bool => $s->isFinal())))
        ->toBe([MerchantStatus::Rejected, MerchantStatus::Disconnected]);
});
