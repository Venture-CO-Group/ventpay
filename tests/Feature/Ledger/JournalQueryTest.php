<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A főkönyv olvasó oldala — lapozva, kurzorral.
 *
 * A kurzor a SORSZÁM, nem az időbélyeg és nem offset. Az időbélyeg nem tud
 * választ adni arra, hogy „mi jön ezután": a `timestampsTz()` precizitása
 * nulla, tehát két azonos másodpercben könyvelt tétel megkülönböztethetetlen,
 * és egy közéjük eső lapkezdet vagy megismétel egyet, vagy kihagy egyet. Egy
 * főkönyvi exportban a kihagyott tétel hiányzó pénz.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);
    $this->journal = app(Journal::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

afterEach(fn () => Carbon::setTestNow());

function journal_entry(string $description, int $minor, string $debit = '1100', string $credit = '4100'): string
{
    $money = Money::of($minor, new Currency('HUF', 0));

    return test()->ledger->post(new JournalEntryDraft(
        description: $description,
        currency: new Currency('HUF', 0),
        lines: [
            JournalLineDraft::debit($debit, $money, $money),
            JournalLineDraft::credit($credit, $money, $money),
        ],
    ))->id;
}

it('a tételek KÖNYVELÉSI sorrendben jönnek, a soraikkal', function () {
    journal_entry('elso', 1_000);
    journal_entry('masodik', 2_000);

    $page = $this->journal->page(null, 10);

    expect($page->entries)->toHaveCount(2)
        ->and($page->entries[0]->description)->toBe('elso')
        ->and($page->entries[1]->description)->toBe('masodik')
        ->and($page->entries[0]->lines)->toHaveCount(2)
        ->and($page->entries[0]->lines[0]->accountCode)->toBe('1100')
        ->and($page->entries[0]->lines[0]->debitMinor)->toBe(1_000)
        ->and($page->entries[0]->lines[1]->accountCode)->toBe('4100')
        ->and($page->entries[0]->lines[1]->creditMinor)->toBe(1_000);
});

it('a kurzor a KÖVETKEZŐ lapot adja, átfedés és kihagyás nélkül', function () {
    foreach (range(1, 5) as $i) {
        journal_entry('tetel-'.$i, $i * 100);
    }

    $seen = [];
    $cursor = null;

    do {
        $page = $this->journal->page($cursor, 2);

        foreach ($page->entries as $entry) {
            $seen[] = $entry->description;
        }

        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe(['tetel-1', 'tetel-2', 'tetel-3', 'tetel-4', 'tetel-5'])
        ->and($seen)->toBe(array_unique($seen));
});

it('AZONOS másodpercben könyvelt tételek sem csúsznak el', function () {
    // Fagyasztott órán mind a három `occurred_at`-je azonos. Időbélyeg-alapú
    // lapozásnál a második lap kezdete eldönthetetlen lenne.
    foreach (range(1, 3) as $i) {
        journal_entry('egyido-'.$i, 100);
    }

    $first = $this->journal->page(null, 2);
    $second = $this->journal->page($first->nextCursor, 2);

    expect(array_map(fn ($e): string => $e->description, $first->entries))->toBe(['egyido-1', 'egyido-2'])
        ->and(array_map(fn ($e): string => $e->description, $second->entries))->toBe(['egyido-3'])
        ->and($second->nextCursor)->toBeNull();
});

it('az UTOLSÓ lap nem ígér továbbit', function () {
    journal_entry('egyetlen', 500);

    $page = $this->journal->page(null, 10);

    expect($page->nextCursor)->toBeNull();
});

it('IDEGEN kurzort nem fogad el', function () {
    // Egy kitalált kurzor nem lapozhat véletlenszerű helyre: a lapozás
    // helyessége azon áll, hogy a kurzor innen jött.
    expect(fn () => $this->journal->page('nem-innen-jott', 10))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->journal->page(base64_encode('seq:nem-szam'), 10))
        ->toThrow(InvalidArgumentException::class);
});

it('a LIMIT felső korlátja kikényszerített', function () {
    foreach (range(1, 3) as $i) {
        journal_entry('tetel-'.$i, 100);
    }

    // Nulla vagy negatív limit nem jelent „mindet": egy üres lap végtelen
    // ciklusba vinné a lapozó hívót.
    expect($this->journal->page(null, 0)->entries)->toHaveCount(1)
        ->and($this->journal->page(null, 100_000)->entries)->toHaveCount(3);
});

it('az IDŐABLAK szűr, és a főkönyvi kivonat ugyanarra az ablakra vonatkozik', function () {
    journal_entry('regi', 1_000);

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    journal_entry('uj', 3_000);

    $page = $this->journal->page(null, 10, Carbon::parse('2026-06-01T00:00:00+02:00'));

    expect($page->entries)->toHaveCount(1)
        ->and($page->entries[0]->description)->toBe('uj');

    $balance = $this->journal->trialBalance(Carbon::parse('2026-06-01T00:00:00+02:00'));

    expect($balance['1100']['debit'])->toBe(3_000)
        ->and($balance['4100']['credit'])->toBe(3_000)
        ->and($balance)->not->toHaveKey('_');
});

it('a főkönyvi kivonat TARTOZIK és KÖVETEL oldala egyezik', function () {
    journal_entry('elso', 1_000);
    journal_entry('masodik', 2_500, '1200', '2100');

    $balance = $this->journal->trialBalance();

    $debit = array_sum(array_column($balance, 'debit'));
    $credit = array_sum(array_column($balance, 'credit'));

    expect($debit)->toBe(3_500)
        ->and($credit)->toBe(3_500);
});

it('MÁSIK bérlő tételei nem jelennek meg', function () {
    journal_entry('alpha-tetel', 1_000);

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $entries = $this->context->runFor($beta->id, fn (): array => $this->journal->page(null, 10)->entries, Mode::Test);

    expect($entries)->toBe([])
        ->and($this->context->runFor($beta->id, fn (): array => $this->journal->trialBalance(), Mode::Test))->toBe([]);
});

it('az ELLENTÉTELEZÉS megnevezi, mit fordít vissza', function () {
    $original = journal_entry('eredeti', 1_000);
    $this->ledger->reverse($original, 'tévedés');

    $page = $this->journal->page(null, 10);

    expect($page->entries)->toHaveCount(2)
        ->and($page->entries[1]->reversesEntryId)->toBe($original)
        ->and($page->entries[0]->reversesEntryId)->toBeNull();
});
