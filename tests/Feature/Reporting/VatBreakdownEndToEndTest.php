<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Accounting\VatBucket;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class, CreatesBillingDocuments::class, LoadsTaxRates::class);

/**
 * M7.10: the VAT breakdown on a REAL database — recorded tax determinations
 * (domestic HU, OSS DE, reverse charge), ledger entries booked by the real
 * poster, and the ledger total computed independently from `Journal` — so the
 * buckets are real ones, not only `unclassified`, and the agreement is not the
 * breakdown compared with its own input.
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant = Tenant::create(['slug' => 'vat-e2e', 'name' => 'VAT e2e', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $scenario = $this->accountingFixture('trial-balance-01.json');

    // Real billing documents instead of the fixture's bare UUIDs, so each can
    // carry a recorded tax determination.
    $real = [];
    foreach (array_keys($scenario['documents']) as $key) {
        $real[$key] = $this->createBillingDocument($this->tenant->id, $key === 'huf' || $key === 'june' ? 'HUF' : 'EUR');
    }
    $scenario['documents'] = $real;

    $determine = function (string $documentId, string $treatment, string $country, int $bps, ?string $rateId): void {
        DB::table('tax_determinations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'tax_rate_id' => $rateId, 'treatment' => $treatment, 'place_of_supply' => $country, 'rate_bps' => $bps,
            'reference' => '', 'grounds' => 'customer_declaration', 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $determine($real['huf'], 'domestic', 'HU', 2_700, $this->loadTaxRate('HU', 'standard', 2_700));
    $determine($real['eur'], 'oss', 'DE', 1_900, $this->loadTaxRate('DE', 'standard', 1_900));
    $determine($real['reverse_charge'], 'reverse_charge', 'DE', 0, null);
    $determine($real['june'], 'domestic', 'HU', 2_700, DB::table('tax_rates')->where('country', 'HU')->where('kind', 'standard')->value('id'));

    $this->postAccountingFixture($scenario, $this->tenant->id);
    $this->period = new ReportPeriod(2026, 5, 'UTC');
});

it('a vödrök valódiak: belföldi, OSS-DE és fordított adózás, és bitre adják a főkönyvi összeget', function () {
    $vat = app(AccountingReports::class)->bundle($this->period)->vat;

    $cells = [];
    foreach ($vat->buckets as $bucket) {
        $cells[$bucket->treatment.'|'.$bucket->country.'|'.$bucket->rateBps] = [$bucket->net->amountMinor, $bucket->vat->amountMinor, $bucket->documents];
    }

    // The HUF document was credited in full: its net and VAT cancel inside the month.
    expect($cells)->toBe([
        'domestic|HU|2700' => [0, 0, 1],
        'oss|DE|1900' => [38_750, 10_463, 1],
        'reverse_charge|DE|0' => [39_050, 0, 1],
    ])->and(array_key_exists(VatBucket::UNCLASSIFIED.'||', $cells))->toBeFalse();

    // The ledger total, computed here from the journal and nothing else.
    $movement = app(Journal::class)->trialBalance($this->period->from, $this->period->to);
    $ledgerVat = $movement['2100']['credit'] - $movement['2100']['debit'];
    $ledgerNet = $movement['4100']['credit'] - $movement['4100']['debit'];

    expect($vat->totalVat())->toBe($ledgerVat)->toBe(10_463)
        ->and($vat->totalNet())->toBe($ledgerNet)->toBe(77_800)
        ->and($vat->ledgerVat->amountMinor)->toBe($ledgerVat)
        ->and($vat->ledgerNet->amountMinor)->toBe($ledgerNet)
        ->and($vat->agreesWithLedger())->toBeTrue()
        ->and($vat->byTreatment()['oss'])->toBe(['net' => 38_750, 'vat' => 10_463])
        ->and($vat->byCountry()['DE'])->toBe(['net' => 77_800, 'vat' => 10_463]);
});
