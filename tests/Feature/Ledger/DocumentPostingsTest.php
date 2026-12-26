<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.10: the ledger's output VAT and revenue, per billing document.
 *
 * The VAT analytics have to add up to the ledger's own total BIT FOR BIT, so
 * their raw material is the ledger's lines, grouped by the document an entry
 * moves — never a second computation of tax from the document's lines.
 */
beforeEach(function () {
    Queue::fake();

    $this->tenant = Tenant::create(['slug' => 'postings', 'name' => 'Postings', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('trial-balance-01.json');
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
    $this->from = Carbon::parse($this->scenario['window']['from']);
    $this->to = Carbon::parse($this->scenario['window']['to']);
});

/**
 * @param  list<DocumentPosting>  $postings
 * @return array<string, int> document id => HUF minor
 */
function postings_by_document(array $postings): array
{
    $byDocument = [];

    foreach ($postings as $posting) {
        $byDocument[$posting->documentId ?? '-'] = $posting->hufMinor;
    }

    return $byDocument;
}

it('a fizetendő ÁFA számlánként a főkönyvi sorokból jön, az aranymintával egyezően', function () {
    $documents = $this->scenario['documents'];
    $expected = [];

    foreach ($this->scenario['expected_vat_by_document'] as $name => $minor) {
        $expected[$documents[$name]] = $minor;
    }

    $postings = app(DocumentPostings::class)->outputVat($this->from, $this->to);

    expect(postings_by_document($postings))->toBe($expected);
});

it('a bevétel számlánként: a fordított adózású számla is megjelenik, ÁFA-sor nélkül', function () {
    $documents = $this->scenario['documents'];
    $expected = [];

    foreach ($this->scenario['expected_revenue_by_document'] as $name => $minor) {
        $expected[$documents[$name]] = $minor;
    }

    $byDocument = postings_by_document(app(DocumentPostings::class)->vatBase($this->from, $this->to));

    ksort($byDocument);
    ksort($expected);

    expect($byDocument)->toBe($expected)
        ->and($byDocument)->not->toHaveKey($documents['june']);
});

it('a számlánkénti összegek összege a főkönyvi kivonat ÁFA- és bevételi összege', function () {
    $postings = app(DocumentPostings::class);
    $trial = app(Journal::class)->trialBalance($this->from, $this->to);

    $vat = array_sum(array_map(fn (DocumentPosting $p): int => $p->hufMinor, $postings->outputVat($this->from, $this->to)));
    $revenue = array_sum(array_map(fn (DocumentPosting $p): int => $p->hufMinor, $postings->vatBase($this->from, $this->to)));

    expect($vat)->toBe($trial['2100']['credit'] - $trial['2100']['debit'])
        ->and($revenue)->toBe($trial['4100']['credit'] - $trial['4100']['debit']);
});

it('a bizonylat nélküli tétel külön, null azonosítójú sorba kerül, és az összeg így is bitre stimmel', function () {
    // A manual entry names no document.
    $huf = new Currency('HUF', 0);
    $money = Money::of(1_000, $huf);

    app(Ledger::class)->post(new JournalEntryDraft(
        description: 'bizonylat nélkül',
        currency: $huf,
        lines: [
            JournalLineDraft::debit('1100', $money, $money),
            JournalLineDraft::credit('2100', $money, $money),
        ],
        occurredAt: new DateTimeImmutable('2026-05-20T10:00:00+00:00'),
    ));

    $postings = app(DocumentPostings::class)->outputVat($this->from, $this->to);
    $byDocument = postings_by_document($postings);

    expect($byDocument['-'])->toBe(1_000)
        ->and(array_sum($byDocument))->toBe(10_463 + 1_000);
});
