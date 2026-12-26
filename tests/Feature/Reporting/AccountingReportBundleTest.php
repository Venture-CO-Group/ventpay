<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class, CreatesBillingDocuments::class);

/**
 * M7.10: what the bundle promises around the figures — the provisional mark
 * follows the ledger switch, the world is named, payouts are "not available",
 * and the number of queries does not grow with the number of documents.
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant = Tenant::create(['slug' => 'bundle', 'name' => 'Bundle', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->accountingFixture('trial-balance-01.json'), $this->tenant->id);
    $this->period = new ReportPeriod(2026, 5, 'UTC');
});

it('a főkönyv kapcsolója dönti el, hogy ideiglenes-e a riport', function () {
    config()->set('ventpay.live.ledger_authoritative', false);
    $off = app(AccountingReports::class)->bundle($this->period)->meta;

    config()->set('ventpay.live.ledger_authoritative', true);
    $on = app(AccountingReports::class)->bundle($this->period)->meta;

    expect($off->provisional)->toBeTrue()->and($off->watermark())->toBe(ReportMeta::PROVISIONAL_MARK)
        ->and($on->provisional)->toBeFalse()->and($on->watermark())->toBeNull();
});

it('a teszt világ riportja teszt világnak mondja magát, és a kifizetés nem elérhető', function () {
    $bundle = app(AccountingReports::class)->bundle($this->period);

    expect($bundle->meta->livemode)->toBeFalse()->and($bundle->psp->payoutStatus)->toBe('not_available');
});

it('a lekérdezések száma nem nő a dokumentumok számával', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(AccountingReports::class)->bundle($this->period);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count(); // cold caches (currencies, accounts)

    $account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $account, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz_hu',
        'active' => true, 'display_name' => 'Számlázz.hu', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $issue = function (int $i) use ($account): void {
        $document = $this->createBillingDocument($this->tenant->id, 'HUF');
        DB::table('fiscal_documents')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $document,
            'invoicer_account_id' => $account, 'kind' => 'invoice', 'state' => 'issued', 'external_id' => 'ext-'.$i,
            'number' => sprintf('VP-2026-%06d', $i), 'is_fiscal' => true, 'idempotency_key' => 'idem-'.$i,
            'issued_at' => sprintf('2026-05-%02dT10:00:00Z', $i + 9), 'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    // One document: the batch reads happen (an empty list skips them).
    $issue(1);
    $count();
    $before = $count();

    for ($i = 2; $i <= 7; $i++) {
        $issue($i);
    }

    $after = $count();

    expect(app(AccountingReports::class)->bundle($this->period)->fiscalDocuments)->toHaveCount(7)
        ->and($after)->toBe($before);
});
