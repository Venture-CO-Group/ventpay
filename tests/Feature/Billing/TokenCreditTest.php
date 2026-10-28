<?php

declare(strict_types=1);

use App\Modules\Billing\Application\TakeBackTokensOfLostDispute;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Jóváírás token-bizonylaton (M6.4b PR 6).
 *
 * Csak a FEL NEM HASZNÁLT érték írható jóvá: ami elfogyott, az teljesített
 * szolgáltatás, a bevétele (4200) és az ÁFÁ-ja marad. A tárcából a tétel még
 * álló tokenjei visszavonódnak, a jóváírás nettója pontosan a tétel még álló
 * értéke, az adója a még álló adó ugyanakkora aránya — egy kerekítéssel. A
 * főkönyvben a kötelezettség (2300) fordul vissza, nem a bevétel.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-10-21T08:00:00Z'));
    config()->set('ventpay.fx.provider', 'mnb');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->loadTaxRate('HU', 'standard', 2_700);

    $customers = app(Customers::class);
    $this->customerId = $customers->create('Vevő Kft.')->id;
    $address = $customers->setBillingAddress($this->customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($this->customerId, 'HUF', $address);

    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id);

    // Kifizetett rendelés, a tárcában 100 token 50 000 nettó értékkel.
    $this->documentId = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $package->id)->id;
    $billing = app(BillingDocuments::class);
    $billing->finalize($this->documentId);
    $billing->markPaid($this->documentId, 'pay-1');
    app(TokenPackageOrders::class)->creditTokens($this->documentId);

    $this->tokens = app(TokenWallets::class);
    $this->wallet = $this->tokens->walletFor($this->customerId, 'ventsign')->id;
    $this->orders = app(TokenPackageOrders::class);
});

afterEach(fn () => Carbon::setTestNow());

function book_everything(string $tenantId): void
{
    $posting = app(PostLedgerEntries::class);

    // As the relay does it: in recorded order, and each booked event marked
    // published — a correction waits for an unpublished finalisation.
    foreach (DB::table('outbox_events')->orderBy('sequence')->get() as $row) {
        $posting->handle(new OutboxEvent(
            name: (string) $row->name,
            payload: json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
            id: (string) $row->id,
            tenantId: $tenantId,
        ));
        DB::table('outbox_events')->where('id', $row->id)->update(['published_at' => now()]);
    }
}

function ledger_balance(string $account): int
{
    return (int) DB::table('journal_lines')->where('account_code', $account)->sum(DB::raw('debit_minor - credit_minor'));
}

it('a fel nem használt 70 tokent visszavonja, és csak az ő értékükre állít ki jóváírást', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');

    $credit = $this->orders->creditUnspent($this->documentId, 'A vevő lemondta a csomagot.', 'refund-1');

    // 30 token 50 000-ből: 15 000 felszabadult; 35 000 áll. Adó: 13 500 a
    // [35 000, 15 000] arányban = 9 450. Bruttó 44 450.
    expect($credit->net->amountMinor)->toBe(35_000)
        ->and($credit->tax->amountMinor)->toBe(9_450)
        ->and($credit->gross->amountMinor)->toBe(44_450)
        ->and($credit->tokens)->toBe(70)
        ->and($this->tokens->balance($this->wallet))->toBe(0);

    $document = app(BillingDocuments::class)->find($this->documentId);
    expect($document->credited->amountMinor)->toBe(44_450)
        ->and($document->creditedTax->amountMinor)->toBe(9_450);

    book_everything($this->tenant->id);

    // A kötelezettség nullán, a bevétel a felhasznált 15 000, az ÁFA a
    // felhasznált rész 4 050-je; a visszajáró 44 450 a 2400-on vár a
    // visszatérítésre.
    expect(ledger_balance('2300'))->toBe(0)
        ->and(ledger_balance('4200'))->toBe(-15_000)
        ->and(ledger_balance('2100'))->toBe(-4_050)
        ->and(ledger_balance('2400'))->toBe(-44_450)
        ->and(ledger_balance('4100'))->toBe(0);
});

it('ugyanazzal a kulccsal másodszor ugyanazt adja — nem von vissza és nem ír jóvá kétszer', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');

    $first = $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-1');
    $second = $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-1');

    expect($second->gross->amountMinor)->toBe($first->gross->amountMinor)
        ->and(DB::table('billing_document_credits')->where('billing_document_id', $this->documentId)->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'token_package.credited')->count())->toBe(1)
        ->and(DB::table('token_transactions')->where('kind', 'refund')->count())->toBe(1);
});

it('ha minden token elfogyott, nincs mit jóváírni', function () {
    $this->tokens->consume($this->wallet, 100, 'env-all');

    expect(fn () => $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-2'))
        ->toThrow(InvalidArgumentException::class, 'nothing unspent');

    expect(DB::table('billing_document_credits')->count())->toBe(0);
});

it('a visszavonás és a jóváírás EGY tranzakció: ha a jóváírás bukik, a tokenek maradnak', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');

    // Más valutájú összeg nem lehet, de egy üres ok a jóváírásban bukik —
    // MIUTÁN a visszavonás már lefutott volna.
    expect(fn () => $this->orders->creditUnspent($this->documentId, '   ', 'refund-3'))->toThrow(InvalidArgumentException::class);

    expect($this->tokens->balance($this->wallet))->toBe(70)
        ->and(DB::table('token_transactions')->where('kind', 'refund')->count())->toBe(0);
});

it('fizetetlen token-bizonylatot nem ír jóvá — azt void-olni kell', function () {
    $packages = app(TokenPackages::class);
    $other = $packages->publish($packages->create('ventsign', 'signatures-10', '10 aláírás', 10, null, 'standard', Money::of(5_000, new Currency('HUF', 0)))->id);
    $open = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $other->id)->id;
    app(BillingDocuments::class)->finalize($open);

    expect(fn () => $this->orders->creditUnspent($open, 'Lemondás.', 'refund-4'))->toThrow(InvalidArgumentException::class, 'void');
});

it('az általános jóváírás token-bizonylatot továbbra sem fogad — csak a fel nem használt értékre szóló', function () {
    expect(fn () => app(BillingDocuments::class)->credit($this->documentId, Money::of(1_000, new Currency('HUF', 0)), 'x', 'k'))
        ->toThrow(InvalidArgumentException::class);
});

it('a jóváírás eseménye scope-pal megy, mellé a token_package.credited a tényleges bontással', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');
    $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-5');

    $credited = json_decode((string) DB::table('outbox_events')->where('name', 'billing_document.credited')->value('payload'), true);
    $token = json_decode((string) DB::table('outbox_events')->where('name', 'token_package.credited')->value('payload'), true);

    expect($credited['ledger_scope'])->toBe('token_package')
        ->and($token)->toMatchArray([
            'billing_document_id' => $this->documentId,
            'total_minor' => 44_450,
            'tax_minor' => 9_450,
            'receivable_relief_minor' => 0,
            'refund_due_minor' => 44_450,
            'currency' => 'HUF',
        ]);
});

it('a parancs a fel nem használt részt írja jóvá, összeg megadása nélkül', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');

    $this->artisan('ventpay:credit-token-order', [
        'tenant' => $this->tenant->id,
        'order' => $this->documentId,
        '--reason' => 'Lemondás.',
        '--key' => 'cli-1',
    ])->expectsOutputToContain('70 unspent token(s) taken back')->assertSuccessful();

    $this->artisan('ventpay:credit-token-order', [
        'tenant' => $this->tenant->id, 'order' => $this->documentId, '--reason' => 'Lemondás.',
    ])->assertFailed();
});

it('ugyanaz a kulcs egy MÁSIK rendelésen nem az első visszavonását kapja — a saját tokenjeit vonja vissza', function () {
    // PR #76 biztonsági review, B1: a visszavonás kulcsa korábban csak a hívó
    // kulcsát vitte, így B rendelés az A visszavonását kapta „ismétlésnek",
    // és olyan helyesbítő ment ki, ami mögött nem vontak vissza tokent.
    $this->tokens->consume($this->wallet, 30, 'env-1');
    $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'same-key');

    $packages = app(TokenPackages::class);
    $other = $packages->publish($packages->create('ventsign', 'signatures-20', '20 aláírás', 20, null, 'standard', Money::of(10_000, new Currency('HUF', 0)))->id);
    $second = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $other->id)->id;
    $billing = app(BillingDocuments::class);
    $billing->finalize($second);
    $billing->markPaid($second, 'pay-2');
    $this->orders->creditTokens($second);

    expect($this->tokens->balance($this->wallet))->toBe(20);

    $credit = $this->orders->creditUnspent($second, 'Lemondás.', 'same-key');

    expect($credit->tokens)->toBe(20)
        ->and($credit->net->amountMinor)->toBe(10_000)
        ->and($this->tokens->balance($this->wallet))->toBe(0);
});

it('fogyasztó app nem küldhet revoke: előtagú fogyasztási kulcsot', function () {
    expect(fn () => $this->tokens->consume($this->wallet, 1, 'revoke:'.$this->documentId.':x'))
        ->toThrow(InvalidArgumentException::class, 'revoke:');
});

it('lejárt, még le nem söpört tételnél a lejárat előbb leíródik — a lejárt rész nem jár vissza', function () {
    $packages = app(TokenPackages::class);
    $expiring = $packages->publish($packages->create('ventsign', 'signatures-exp', '10 aláírás', 10, 30, 'standard', Money::of(10_000, new Currency('HUF', 0)))->id);
    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $expiring->id)->id;
    $billing = app(BillingDocuments::class);
    $billing->finalize($document);
    $billing->markPaid($document, 'pay-3');
    $this->orders->creditTokens($document);

    Carbon::setTestNow(now()->addDays(31));

    expect(fn () => $this->orders->creditUnspent($document, 'Lemondás.', 'late'))
        ->toThrow(InvalidArgumentException::class, 'nothing unspent');

    // Nincs jóváírás. A lejárat leírása a visszautasítással együtt visszagördül
    // — a napi söprés írja le, bevételként, ahogy minden lejáratot.
    expect(DB::table('billing_document_credits')->where('billing_document_id', $document)->count())->toBe(0);

    $this->tokens->expire(now());
    expect(DB::table('outbox_events')->where('name', 'tokens.expired')->count())->toBe(1);
});

it('a visszavonás a fogyasztó appnak is kimegy terhelésként', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');
    $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-6');

    $debits = DB::table('outbox_events')->where('name', 'token_wallet.debited')->get()
        ->map(fn (object $row): array => json_decode((string) $row->payload, true))
        ->filter(fn (array $p): bool => str_starts_with((string) $p['consumption_key'], 'revoke:'))
        ->values();

    expect($debits)->toHaveCount(1)->and($debits[0]['tokens'])->toBe(70);
});

it('kerekítő esetben sem ír jóvá több adót, mint ami a még álló nettó arányában jár', function () {
    // 7 token 1 001 Ft nettóért, 27%: az adó 270 (nem pontos). 3 token
    // elfogy: 429 szabadul fel, 572 áll. A jóváírás adója a még álló 270
    // [572, 429] arányában, largest remainderrel: 154.
    $packages = app(TokenPackages::class);
    $odd = $packages->publish($packages->create('ventsign', 'signatures-7', '7 aláírás', 7, null, 'standard', Money::of(1_001, new Currency('HUF', 0)))->id);
    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $odd->id)->id;
    $billing = app(BillingDocuments::class);
    $billing->finalize($document);
    $billing->markPaid($document, 'pay-4');
    $this->orders->creditTokens($document);

    $this->tokens->consume($this->wallet, 100 + 3, 'env-odd');

    $credit = $this->orders->creditUnspent($document, 'Lemondás.', 'odd');
    $documentRef = $billing->find($document);

    expect($documentRef->tax->amountMinor)->toBe(270)
        ->and($credit->net->amountMinor)->toBe(572)
        ->and($credit->tax->amountMinor)->toBe(154)
        ->and($credit->gross->amountMinor)->toBe(726)
        // A felhasznált rész adója a számlán marad: 270 − 154 = 116.
        ->and($documentRef->tax->minus($documentRef->creditedTax)->amountMinor)->toBe(116);
});

it('TULAJDONSÁG: a jóváírt és a megmaradó adó bitre a számla adója, és a 2300 nullára fut', function () {
    mt_srand(20261028);
    $packages = app(TokenPackages::class);
    $billing = app(BillingDocuments::class);
    // Előbb a kezdő tétel fogy el, hogy minden kör a SAJÁT tételét érje.
    $this->tokens->consume($this->wallet, 100, 'drain-initial');

    for ($round = 0; $round < 20; $round++) {
        $tokens = mt_rand(2, 40);
        $price = mt_rand(100, 99_999);
        $package = $packages->publish($packages->create('ventsign', 'prop-'.$round, 'P', $tokens, null, 'standard', Money::of($price, new Currency('HUF', 0)))->id);
        $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $package->id)->id;
        $billing->finalize($document);
        $billing->markPaid($document, 'pay-p'.$round);

        $this->orders->creditTokens($document);

        $wallet = $this->tokens->walletFor($this->customerId, 'ventsign')->id;
        $spend = mt_rand(0, $tokens - 1);
        // Előbb a korábbi körök maradékát is elviszi a FIFO — a tétel ettől
        // csak kevesebb; a jóváírás a SAJÁT még álló részére szól.
        if ($spend > 0) {
            $this->tokens->consume($wallet, $spend, "prop-c{$round}");
        }

        try {
            $credit = $this->orders->creditUnspent($document, 'Lemondás.', 'prop-'.$round);
        } catch (InvalidArgumentException) {
            continue; // semmi nem maradt a tételen
        }

        $ref = $billing->find($document);
        $lot = DB::table('token_transactions')->where('billing_document_id', $document)->first(['id', 'value_minor']);
        $released = (int) DB::table('token_allocations')->where('lot_id', $lot->id)->sum('value_minor');

        // Az ARÁNYOS elosztás, függetlenül számolva: a számla adója a
        // [jóváírt nettó, megmaradó nettó] arányában.
        $netOfDocument = $ref->total->minus($ref->tax);
        [$expectedTax] = $ref->tax->allocate([$credit->net->amountMinor, $netOfDocument->minus($credit->net)->amountMinor]);

        expect($credit->tax->amountMinor)->toBe($expectedTax->amountMinor, "round {$round}: proportional tax")
            ->and($credit->tax->plus($ref->tax->minus($ref->creditedTax))->amountMinor)->toBe($ref->tax->amountMinor, "round {$round}: tax")
            ->and($released)->toBe((int) $lot->value_minor, "round {$round}: the lot released exactly N")
            ->and($credit->gross->amountMinor)->toBe($credit->net->plus($credit->tax)->amountMinor)
            ->and($ref->creditedTax->amountMinor)->toBeLessThanOrEqual($ref->tax->amountMinor);
    }
});

it('a visszavonás után a tételből már nem lehet fogyasztani', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');
    $this->orders->creditUnspent($this->documentId, 'Lemondás.', 'refund-7');

    expect(fn () => $this->tokens->consume($this->wallet, 1, 'env-after'))
        ->toThrow(InsufficientTokens::class);
});

it('a parancs a túl hosszú kulcsot érthetően elutasítja', function () {
    $this->artisan('ventpay:credit-token-order', [
        'tenant' => $this->tenant->id, 'order' => $this->documentId, '--reason' => 'Lemondás.', '--key' => str_repeat('k', 151),
    ])->expectsOutputToContain('at most 150')->assertFailed();
});

function lost_dispute_on_order(object $test, int $amount): array
{
    $paymentId = (string) Str::uuid();
    $disputeId = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => $test->tenant->id, 'billing_document_id' => $test->documentId, 'customer_id' => $test->customerId,
        'state' => 'succeeded', 'amount_minor' => 63_500, 'currency' => 'HUF', 'gateway_reference' => 'pi_'.Str::random(6), 'settled_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('disputes')->insert([
        'id' => $disputeId, 'tenant_id' => $test->tenant->id, 'payment_id' => $paymentId, 'gateway_reference' => 'dp_'.Str::random(6),
        'state' => 'lost', 'amount_minor' => $amount, 'currency' => 'HUF', 'opened_at' => now(), 'resolved_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$paymentId, $disputeId, new OutboxEvent('dispute.lost', [
        'dispute_id' => $disputeId, 'payment_id' => $paymentId, 'customer_id' => $test->customerId,
        'billing_document_id' => $test->documentId, 'amount_minor' => $amount, 'currency' => 'HUF', 'entitlement_decision' => 'revoke',
    ], (string) Str::uuid(), $test->tenant->id, mode: Mode::Test)];
}

function run_take_back(object $test, string $disputeId): void
{
    app()->call([new TakeBackTokensOfLostDispute($test->tenant->id, $test->documentId, $disputeId, Mode::Test), 'handle']);
}

it('#87: a dispute.lost listener csak sorba tesz — soha nem dob, így a főkönyv és a többi listener nem vár rá', function () {
    [, $disputeId, $lost] = lost_dispute_on_order($this, 63_500);

    event($lost);

    Queue::assertPushed(TakeBackTokensOfLostDispute::class, fn (TakeBackTokensOfLostDispute $job): bool => $job->disputeId === $disputeId && $job->billingDocumentId === $this->documentId);
    expect(DB::table('billing_document_credits')->count())->toBe(0);
});

it('#87: teljes elvesztett chargeback — a fel nem használt tokenek visszavonva, a jóváírás a követelést csökkenti, visszajárót nem könyvel', function () {
    $this->tokens->consume($this->wallet, 30, 'env-1');
    [, $disputeId] = lost_dispute_on_order($this, 63_500);

    run_take_back($this, $disputeId);
    // A queue újrapróbálása ugyanaz a jóváírás, nem egy második.
    run_take_back($this, $disputeId);

    expect($this->tokens->balance($this->wallet))->toBe(0)
        ->and(DB::table('billing_document_credits')->count())->toBe(1);

    $credit = DB::table('billing_document_credits')->first();
    expect((int) $credit->amount_minor)->toBe(44_450)
        ->and((int) $credit->receivable_relief_minor)->toBe(44_450)
        ->and((int) $credit->refund_due_minor)->toBe(0)
        ->and($credit->idempotency_key)->toBe('dispute-lost:'.$disputeId);
});

it('#87: RÉSZLEGES elvesztett vita — nincs automatikus visszavonás, ember dönt (riasztás)', function () {
    $raised = [];
    app()->instance(OperatorAlerts::class, new class($raised) implements OperatorAlerts
    {
        public function __construct(private array &$raised) {}

        public function raise(OperatorAlert $alert): void
        {
            $this->raised[] = $alert;
        }
    });
    [, $disputeId] = lost_dispute_on_order($this, 6_350);

    run_take_back($this, $disputeId);

    expect(DB::table('billing_document_credits')->count())->toBe(0)
        ->and($this->tokens->balance($this->wallet))->toBe(100)
        ->and($raised)->toHaveCount(1)
        ->and($raised[0]->name)->toBe('token_order.dispute_partial');
});

it('#87: mindent elhasznált rendelésen nincs jóváírás', function () {
    $this->tokens->consume($this->wallet, 100, 'env-all');
    [, $disputeId] = lost_dispute_on_order($this, 63_500);

    run_take_back($this, $disputeId);

    expect(DB::table('billing_document_credits')->count())->toBe(0);
});
