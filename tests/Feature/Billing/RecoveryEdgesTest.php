<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #91, a két szél, amit a megtérülés nem bont fel magától (A15
 * review-k): más pénznemű befizetés, és egy megtérült fizetés visszatérítése.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'rec-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF', withTaxDetermination: true);
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'subtotal_minor' => 10_000, 'tax_minor' => 2_700, 'total_minor' => 12_700,
        'status' => 'open', 'finalized_at' => now(),
    ]);
    DB::table('billing_documents')->where('id', $this->documentId)->update(['status' => 'uncollectible', 'written_off_at' => now()]);
});

it('más pénznemű befizetés a leírt követelésre NEM bontódik — hangos napló, könyvelés nélkül', function () {
    Log::spy();

    app(BillingDocuments::class)->recordRecovery($this->documentId, (string) Str::uuid(), Money::of(3_000, new Currency('EUR', 2)), now());

    expect(DB::table('outbox_events')->where('name', 'billing_document.recovered')->count())->toBe(0)
        ->and(DB::table('billing_document_recoveries')->count())->toBe(0)
        ->and((int) DB::table('billing_documents')->where('id', $this->documentId)->value('recovered_minor'))->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'another currency'))->once();
});

it('egy megtérült fizetés visszatérítése hibanaplót ad a kézi ellentételezéshez', function () {
    $paymentId = (string) Str::uuid();
    app(BillingDocuments::class)->recordRecovery($this->documentId, $paymentId, Money::of(12_700, new Currency('HUF', 0)), now());

    Log::spy();

    Event::dispatch(new OutboxEvent('payment.refunded', [
        'payment_id' => $paymentId, 'refund_id' => (string) Str::uuid(), 'amount_minor' => 12_700, 'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id, now()->toIso8601String(), Mode::Test));

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'recovery of a written-off claim was refunded'))->once();
});

it('egy nem megtérült fizetés visszatérítése nem riaszt', function () {
    Log::spy();

    Event::dispatch(new OutboxEvent('payment.refunded', [
        'payment_id' => (string) Str::uuid(), 'refund_id' => (string) Str::uuid(), 'amount_minor' => 100, 'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id, now()->toIso8601String(), Mode::Test));

    Log::shouldNotHaveReceived('error', [Mockery::on(fn ($m) => str_contains((string) $m, 'recovery of a written-off claim'))]);
});
