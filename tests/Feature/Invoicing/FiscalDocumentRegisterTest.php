<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalDocumentRegister;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * M7.10: the fiscal document list of an accounting period — the invoicer's
 * OWN serial numbers, as stored. Nothing here generates or alters a number
 * (6th prohibition): a row without a number is not in the list.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'register', 'name' => 'Register', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->account, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz_hu',
        'active' => true, 'display_name' => 'Számlázz.hu', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function register_fiscal(object $test, string $documentId, string $kind, string $state, ?string $number, ?string $issuedAt, bool $fiscal = true): void
{
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $test->account, 'kind' => $kind, 'state' => $state,
        'external_id' => $state === 'issued' ? 'ext-'.Str::random(6) : null, 'number' => $number, 'is_fiscal' => $fiscal,
        'idempotency_key' => 'idem-'.Str::random(8), 'issued_at' => $issuedAt, 'attempts' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('a kiállított okiratokat a számlázó saját sorszámával adja, kiállítás szerinti sorrendben', function () {
    $a = $this->createBillingDocument($this->tenant->id, 'HUF');
    $b = $this->createBillingDocument($this->tenant->id, 'HUF');

    register_fiscal($this, $b, 'invoice', 'issued', 'VP-2026-000002', '2026-05-12T10:00:00Z');
    register_fiscal($this, $a, 'invoice', 'issued', 'VP-2026-000001', '2026-05-03T10:00:00Z');
    register_fiscal($this, $a, 'storno', 'issued', 'VP-2026-000003', '2026-05-20T10:00:00Z');

    $rows = app(FiscalDocumentRegister::class)->issuedBetween(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z'));

    expect(array_map(fn ($r): string => $r->number, $rows))->toBe(['VP-2026-000001', 'VP-2026-000002', 'VP-2026-000003'])
        ->and($rows[2]->kind->value)->toBe('storno')
        ->and($rows[0]->billingDocumentId)->toBe($a)
        ->and($rows[0]->isFiscal)->toBeTrue();
});

it('csak a kiállított és számozott okirat kerül a listába, és csak az ablakból', function () {
    [$a, $b, $c, $d] = array_map(fn () => $this->createBillingDocument($this->tenant->id, 'HUF'), range(1, 4));

    register_fiscal($this, $a, 'invoice', 'issued', 'VP-2026-000010', '2026-05-31T23:59:59Z');
    register_fiscal($this, $b, 'invoice', 'issued', 'VP-2026-000011', '2026-06-01T00:00:00Z');
    register_fiscal($this, $c, 'invoice', 'failed', null, null);
    register_fiscal($this, $d, 'invoice', 'pending', null, null);

    $rows = app(FiscalDocumentRegister::class)->issuedBetween(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z'));

    expect(array_map(fn ($r): string => $r->number, $rows))->toBe(['VP-2026-000010']);
});

it('a nem fiskális (teszt) okirat jelölve van, és nem tűnik el', function () {
    $a = $this->createBillingDocument($this->tenant->id, 'HUF');

    register_fiscal($this, $a, 'invoice', 'issued', 'TEST-0001', '2026-05-05T10:00:00Z', fiscal: false);

    $rows = app(FiscalDocumentRegister::class)->issuedBetween(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z'));

    expect($rows)->toHaveCount(1)->and($rows[0]->isFiscal)->toBeFalse();
});

it('a másik bérlő okirata nem látszik', function () {
    $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'timezone' => 'Europe/Budapest']);
    $context = app(TenantContext::class);

    $context->bind($other->id, Mode::Test);
    $document = $this->createBillingDocument($other->id, 'HUF');
    $account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $account, 'tenant_id' => $other->id, 'provider' => 'szamlazz_hu', 'active' => true,
        'display_name' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $other->id, 'billing_document_id' => $document,
        'invoicer_account_id' => $account, 'kind' => 'invoice', 'state' => 'issued', 'external_id' => 'e', 'number' => 'OTHER-1',
        'is_fiscal' => true, 'idempotency_key' => 'k', 'issued_at' => '2026-05-05T10:00:00Z', 'attempts' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $context->bind($this->tenant->id, Mode::Test);

    expect(app(FiscalDocumentRegister::class)->issuedBetween(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z')))->toBe([]);
});
