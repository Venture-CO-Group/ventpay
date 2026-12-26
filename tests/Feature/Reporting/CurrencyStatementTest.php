<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Application\CurrencyStatementRunner;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.11: the statement is read through the Ledger's Domain, inside the bound
 * tenant and world, live data by default, provisional while the ledger is not
 * the book of record.
 */
beforeEach(function () {
    Queue::fake();

    $this->tenant = Tenant::create(['slug' => 'cs-a', 'name' => 'CS A', 'timezone' => 'UTC']);
    $this->other = Tenant::create(['slug' => 'cs-b', 'name' => 'CS B', 'timezone' => 'UTC']);
    $this->context = app(TenantContext::class);
    $this->scenario = $this->accountingFixture('currency-statement-01.json');
});

it('a futtató alapból csak ÉLŐ adatot olvas; a teszt világ csak kérésre', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->scenario, $this->tenant->id);

    $runner = app(CurrencyStatementRunner::class);

    expect($runner->runMonth($this->tenant->id, 2026, 5)->statements)->toBe([])
        ->and($runner->runMonth($this->tenant->id, 2026, 5)->meta->livemode)->toBeTrue()
        ->and($runner->runMonth($this->tenant->id, 2026, 5, Mode::Test)->statements)->toHaveCount(2)
        ->and($runner->runMonth($this->tenant->id, 2026, 5, Mode::Test)->meta->livemode)->toBeFalse();
});

it('az élő világ adata nem látszik a tesztben, és a másik bérlőé sem', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    $this->postAccountingFixture($this->scenario, $this->tenant->id);

    $period = new ReportPeriod(2026, 5, 'UTC');

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(CurrencyStatements::class)->forPeriod($period)->statements)->toBe([]);

    $this->context->bind($this->other->id, Mode::Live);
    expect(app(CurrencyStatements::class)->forPeriod($period)->statements)->toBe([]);

    $this->context->bind($this->tenant->id, Mode::Live);
    expect(app(CurrencyStatements::class)->forPeriod($period)->statements)->toHaveCount(2);
});

it('a nyitó az időszak előtt könyveltek összege, a deviza nyitó egyenleggel és mozgás nélkül is szerepel', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->scenario, $this->tenant->id);

    // The EUR documents are May's: June has no EUR movement, yet EUR is listed with its carried balances.
    $june = app(CurrencyStatementRunner::class)->runMonth($this->tenant->id, 2026, 6, Mode::Test);

    expect($june->forCurrency('EUR')?->lines)->toHaveCount(3)
        ->and($june->forCurrency('EUR')?->debits()->amountMinor)->toBe(0)
        ->and($june->forCurrency('EUR')?->lines[0]->opening->amountMinor)->toBe(22_700);
});

it('IDEIGLENES, amíg a főkönyv nem hiteles', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
    $period = new ReportPeriod(2026, 5, 'UTC');

    config()->set('ventpay.live.ledger_authoritative', false);
    expect(app(CurrencyStatements::class)->forPeriod($period)->meta->provisional)->toBeTrue()
        ->and(app(CurrencyStatements::class)->forPeriod($period)->meta->watermark())->toContain('IDEIGLENES');

    config()->set('ventpay.live.ledger_authoritative', true);
    expect(app(CurrencyStatements::class)->forPeriod($period)->meta->provisional)->toBeFalse();
});

it('a főkönyvet nem írja: a sorok és a bejegyzések száma változatlan', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->scenario, $this->tenant->id);

    $before = [DB::table('journal_entries')->count(), DB::table('journal_lines')->count()];
    app(CurrencyStatements::class)->forPeriod(new ReportPeriod(2026, 5, 'UTC'));

    expect([DB::table('journal_entries')->count(), DB::table('journal_lines')->count()])->toBe($before);
});

it('az üres főkönyvre üres kimutatás jön, nem hiba', function () {
    $this->context->bind($this->tenant->id, Mode::Test);

    $bundle = app(CurrencyStatements::class)->forPeriod(new ReportPeriod(2026, 5, 'UTC'));

    expect($bundle->statements)->toBe([])->and($bundle->withheld)->toBeFalse();
});

it('a visszatartott jelzés a nyitót is lefedi: az ablak eleje nyitott, nem az időszak kezdete', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $period = new ReportPeriod(2026, 5, 'UTC');

    $real = app(Journal::class);
    $journal = Mockery::mock(Journal::class);
    $journal->shouldReceive('settledBelow')->andReturn($real->settledBelow());
    // An entry from BEFORE the period that is still unsettled moves the opening: it must be reported.
    $journal->shouldReceive('withheld')->once()
        ->with(null, Mockery::on(fn ($to): bool => $to->equalTo($period->to)), Mockery::type('int'))
        ->andReturn(true);
    $this->app->instance(Journal::class, $journal);

    expect(app(CurrencyStatements::class)->forPeriod($period)->withheld)->toBeTrue();
});
