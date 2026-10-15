<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\CustomerCredits;
use App\Modules\Billing\Domain\Documents\CreditAppliedEvent;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #93 (b), tulajdonosi döntés (2026-10-15): a visszajött
 * visszatérítés a vevő jóváírása lesz, és a KÖVETKEZŐ bizonylatát egyenlíti
 * ki elsőként — kiegyenlítés, nem árengedmény.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

function credit_draft(string $tenantId, int $total, int $tax, string $currency = 'HUF', ?string $customerId = null): string
{
    $id = test()->createBillingDocument($tenantId, $currency, withTaxDetermination: true);

    if ($customerId !== null) {
        DB::table('billing_documents')->where('id', $id)->update(['customer_id' => $customerId]);
    }

    DB::table('billing_document_lines')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'billing_document_id' => $id,
        'line_number' => 1, 'kind' => 'subscription', 'quantity' => 1, 'unit_amount_minor' => $total - $tax,
        'amount_minor' => $total - $tax, 'currency' => $currency, 'tax_amount_minor' => $tax,
        'period_start' => now(), 'period_end' => now()->addMonth(), 'tax_point_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('billing_documents')->where('id', $id)->update([
        'subtotal_minor' => $total - $tax, 'tax_minor' => $tax, 'total_minor' => $total,
    ]);

    return $id;
}

function returned_refund(string $customerId, int $amount, string $refundId, string $currency = 'HUF'): void
{
    Event::dispatch(new OutboxEvent('payment.refund_reversed', [
        'payment_id' => (string) Str::uuid(),
        'refund_id' => $refundId,
        'customer_id' => $customerId,
        'amount_minor' => $amount,
        'currency' => $currency,
    ], (string) Str::uuid(), test()->tenant->id, now()->toIso8601String(), Mode::Test));
}

it('a visszajött visszatérítés jóváírást nyit — egyszer, akárhányszor jön az értesítés', function () {
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    $refundId = (string) Str::uuid();

    returned_refund($customerId, 5_000, $refundId);
    returned_refund($customerId, 5_000, $refundId);

    expect(DB::table('customer_credits')->count())->toBe(1)
        ->and(app(CustomerCredits::class)->available($customerId, 'HUF')->amountMinor)->toBe(5_000);
});

it('a bizonylatnál KISEBB jóváírás nem egyenlít ki részben — megvárja azt a bizonylatot, amit egészben fed', function () {
    // A15 security review: egy részben kiegyenlített nyitott bizonylatot
    // minden helyesbítő, void, leírás és ÁFA-visszafordítás rosszul könyvelne.
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    returned_refund($customerId, 5_000, (string) Str::uuid());

    $document = app(BillingDocuments::class)->finalize($documentId);

    expect($document->status)->toBe(DocumentStatus::Open)
        ->and($document->outstanding()->amountMinor)->toBe(12_700)
        ->and(app(CustomerCredits::class)->available($customerId, 'HUF')->amountMinor)->toBe(5_000)
        ->and(DB::table('outbox_events')->where('name', CreditAppliedEvent::NAME)->count())->toBe(0);
});

it('a teljes összeget fedő jóváírás után egy helyesbítő VISSZAJÁRÓ lesz — a jóváírás fizetésnek számít', function () {
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    returned_refund($customerId, 12_700, (string) Str::uuid());
    app(BillingDocuments::class)->finalize($documentId);

    app(BillingDocuments::class)->credit($documentId, Money::of(5_000, new Currency('HUF', 0)), 'Elállás', 'k-cc');

    $credited = json_decode((string) DB::table('outbox_events')->where('name', 'billing_document.credited')->value('payload'), true);

    expect($credited['refund_due_minor'])->toBe(5_000)
        ->and($credited['receivable_relief_minor'])->toBe(0);
});

it('a teljes összeget fedő jóváírás a bizonylatot ki is fizeti — semmit nem kell terhelni, a maradék jóváírás megmarad', function () {
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    returned_refund($customerId, 20_000, (string) Str::uuid());

    $document = app(BillingDocuments::class)->finalize($documentId);

    expect($document->status)->toBe(DocumentStatus::Paid)
        ->and($document->creditApplied?->amountMinor)->toBe(12_700)
        ->and(app(CustomerCredits::class)->available($customerId, 'HUF')->amountMinor)->toBe(7_300)
        ->and(DB::table('outbox_events')->where('name', 'billing_document.paid')->count())->toBe(1);
});

it('más pénznemű jóváírás nem egyenlít ki — átváltás nélkül nincs kiegyenlítés', function () {
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700, 'EUR');
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    returned_refund($customerId, 5_000, (string) Str::uuid(), 'HUF');

    $document = app(BillingDocuments::class)->finalize($documentId);

    expect($document->outstanding()->amountMinor)->toBe(12_700)
        ->and(DB::table('outbox_events')->where('name', CreditAppliedEvent::NAME)->count())->toBe(0);
});

it('a kiegyenlített összeg csak nőhet, és csak nyitott bizonylaton mozog — az adatbázis is őrzi', function () {
    $documentId = credit_draft($this->tenant->id, 12_700, 2_700);
    app(BillingDocuments::class)->finalize($documentId);
    app(BillingDocuments::class)->markPaid($documentId, 'pi_test');

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['credit_applied_minor' => 100]))
        ->toThrow(QueryException::class, 'only while it is open');
});
