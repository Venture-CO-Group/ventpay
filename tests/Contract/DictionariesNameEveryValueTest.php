<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Dunning\Domain\DunningAttemptOutcome;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Dunning\Domain\ScheduleStepStatus;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentState;
use App\Modules\Ledger\Domain\LedgerAccountType;
use App\Modules\Metering\Domain\TokenTransactionKind;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Tax\Domain\TaxTreatment;

/**
 * Minden érték, amit egy admin képernyő kiír, MINDKÉT szótárban szót kap.
 *
 * A money rail B2 hibájának általánosítása: egy érték, aminek nincs szava,
 * nem üres cellát ad, hanem a nyers kulcsot rajzolja ki — `documentStatus.
 * uncollectible` ott, ahol azt kellene olvasni, hogy a követelést leírták. A
 * forrás mindenhol az enum maga: aki új esetet vesz fel, ezen bukik el.
 */
it('a szótár blokkja pontosan az enum eseteit sorolja', function (string $block, string $enum, string $locale) {
    $source = (string) file_get_contents(base_path("resources/js/admin/i18n/{$locale}.ts"));

    preg_match('/\n    '.preg_quote($block, '/').': \{(.*?)\n    \},/s', $source, $found);

    expect($found)->not->toBeEmpty("Nincs `{$block}` blokk a {$locale}.ts-ben.");

    preg_match_all('/^\s{8}([a-z_]+):/m', $found[1], $keys);

    /** @var class-string<BackedEnum> $enum */
    $cases = array_map(fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
    $declared = $keys[1];

    sort($cases);
    sort($declared);

    expect($declared)->toBe($cases, "A {$locale} `{$block}` blokkja elmozdult a(z) {$enum} alól.");
})->with([
    ['documentStatus', DocumentStatus::class],
    ['lineKind', LineKind::class],
    ['taxTreatment', TaxTreatment::class],
    ['fiscalKind', FiscalDocumentKind::class],
    ['fiscalState', FiscalDocumentState::class],
    ['paymentState', PaymentState::class],
    ['disputeState', DisputeState::class],
    ['disputeReason', DisputeReason::class],
    ['dunningState', DunningState::class],
    ['dunningOutcome', DunningAttemptOutcome::class],
    ['scheduleStatus', ScheduleStepStatus::class],
    ['accountType', LedgerAccountType::class],
    ['tokenKind', TokenTransactionKind::class],
    ['pricingModel', PricingModel::class],
    ['couponDuration', CouponDuration::class],
    // Connect V6a: the merchant screens.
    ['merchantStatus', MerchantStatus::class],
    ['merchantPaymentStatus', MerchantPaymentStatus::class],
    ['merchantRefundStatus', MerchantRefundStatus::class],
    ['merchantPurpose', MerchantPaymentPurpose::class],
    ['merchantFailureCode', MerchantPaymentFailureCode::class],
    ['disabledReason', DisabledReason::class],
    ['requirementCode', RequirementCode::class],
])->with(['en', 'hu']);

it('a FiscalDocumentState pontosan a séma CHECK kényszerének értékeit sorolja', function () {
    // A négy állapot a képernyő előtt CSAK ebben a kényszerben élt. Most egy
    // enum is sorolja — és a kettő nem csúszhat szét csendben.
    $migration = (string) file_get_contents(database_path('migrations/2026_09_20_100000_create_fiscal_document_tables.php'));

    preg_match('/fiscal_documents_state_allowed\\s+check \\(state in \\(([^)]*)\\)\\)/', $migration, $check);

    expect($check)->not->toBeEmpty('Nem találom a fiscal_documents_state_allowed kényszert.');

    preg_match_all("/\\\\'([a-z_]+)\\\\'/", $check[1], $values);

    $allowed = $values[1];
    $cases = array_map(fn (FiscalDocumentState $s): string => $s->value, FiscalDocumentState::cases());

    sort($allowed);
    sort($cases);

    expect($allowed)->not->toBeEmpty()->and($cases)->toBe($allowed);
});

it('a dunning enumok pontosan a séma CHECK kényszereinek értékeit sorolják', function (string $migration, string $constraint, string $enum) {
    // Az ELSŐ előfordulás: egy migráció `up()`-ja előbb áll, mint a `down()`,
    // és a kimenet-kényszert egy későbbi migráció bővítette.
    $source = (string) file_get_contents(database_path('migrations/'.$migration));

    preg_match('/'.$constraint.'\\s+check \\((?:state|outcome|type|kind) in \\(([^)]*)\\)\\)/', $source, $check);

    expect($check)->not->toBeEmpty("Nem találom a(z) {$constraint} kényszert.");

    preg_match_all("/'([a-z_]+)'/", $check[1], $values);

    /** @var class-string<BackedEnum> $enum */
    $cases = array_map(fn (BackedEnum $c): string => (string) $c->value, $enum::cases());
    $allowed = $values[1];

    sort($allowed);
    sort($cases);

    expect($allowed)->not->toBeEmpty()->and($cases)->toBe($allowed);
})->with([
    ['2026_09_22_100000_create_dunning_tables.php', 'dunning_processes_state_allowed', DunningState::class],
    ['2026_10_28_100000_a_dunning_attempt_can_be_paused.php', 'dunning_attempts_outcome_allowed', DunningAttemptOutcome::class],
    ['2026_09_10_130000_create_ledger_accounts_table.php', 'ledger_accounts_type_known', LedgerAccountType::class],
    ['2026_10_18_100000_token_movements_can_be_compacted.php', 'token_transactions_kind_allowed', TokenTransactionKind::class],
]);
