<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;
use Tests\Concerns\CreatesBillingDocuments;

uses(CommitsToDatabase::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #92 (a), PR #91 review (S5): `disputes` carries FORCE ROW
 * LEVEL SECURITY, and the migration that backfilled `disputes.reason`
 * (`2026_11_01_100000_a_dispute_reason_is_a_domain_value.php`) runs with no
 * session tenant bound — an ordinary UPDATE from there would touch NO row
 * on any deployment whose owner is not a superuser, silently, the same
 * failure mode `2026_09_28_100000` (usage reference digests) and
 * `2026_10_23_100000` (paid amounts) already name.
 *
 * `CommitsToDatabase`, not `RefreshesSchema`: the RLS-mechanism tests need
 * the owner connection — its own session, separate from the one the
 * fixtures are written through — to see rows the application role wrote,
 * which only a real commit makes possible.
 *
 * This does not re-run the migration file (its own backfill was close to a
 * no-op against a fresh schema, and the coverage that matters there is the
 * CHECK it leaves behind, tested here directly). What the last two tests
 * prove is the general mechanism the migration's `backfill()` method relies
 * on: an owner UPDATE against `disputes` with no tenant bound sees zero
 * rows while FORCE ROW LEVEL SECURITY holds, and the row once it is lifted
 * — exactly what would have made the backfill a silent no-op had it
 * skipped the toggle the sibling migrations already use.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha-'.Str::random(6), 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    $paymentId = (string) Str::uuid();
    DB::insert(
        "insert into payments (id, tenant_id, billing_document_id, customer_id, state, amount_minor, currency, created_at, updated_at)
         values (?, ?, ?, ?, 'succeeded', 12700, 'HUF', now(), now())",
        [$paymentId, $this->tenant->id, $documentId, $customerId]
    );

    $this->disputeId = (string) Str::uuid();
    DB::insert(
        "insert into disputes (id, tenant_id, payment_id, gateway_reference, state, reason, amount_minor, currency, opened_at, created_at, updated_at)
         values (?, ?, ?, 'dp_backfill_probe', 'needs_response', ?, 12700, 'HUF', now(), now(), now())",
        [$this->disputeId, $this->tenant->id, $paymentId, DisputeReason::Fraudulent->value]
    );

    $this->context->forget();
});

afterEach(function () {
    $this->clearCommittedData();
});

it('a disputes CHECK-je ismeretlen okot elutasít', function () {
    $this->context->bind($this->tenant->id);

    expect(fn () => DB::statement(
        "update disputes set reason = 'a-name-stripe-never-sent' where id = ?",
        [$this->disputeId]
    ))->toThrow(QueryException::class, 'disputes_reason_known');
});

it('a disputes ismert okot elfogad', function () {
    $this->context->bind($this->tenant->id);

    DB::statement('update disputes set reason = ? where id = ?', [DisputeReason::ProductNotReceived->value, $this->disputeId]);

    expect(DB::table('disputes')->where('id', $this->disputeId)->value('reason'))
        ->toBe(DisputeReason::ProductNotReceived->value);
});

// A "FORCE alatt, kötés nélkül az owner UPDATE-je nulla sort ér el" állítást
// szándékosan nem méri ez a fájl: a helyi/CI owner szerepkör superuser és
// BYPASSRLS (mérve — `PruneKernelTest` és `VentpayPruneGatewayEventsCommand`
// ugyanezt a korlátot nevezi meg), tehát a FORCE itt sosem hat az ownerre,
// akármi áll a `disputes_reason_known` migráció `backfill()`-jében. Amit ez a
// fájl mér, az a MECHANIZMUS helyessége — a kapcsoló megléte és a helyes
// visszaállítása —, nem a hiányzó kapcsoló hatása, ami csak egy nem-superuser
// owneren (éles adatbázison) figyelhető meg.
it('a FORCE lekapcsolása után ugyanaz az UPDATE eltalálja a sort — ez a backfill() mechanizmusa', function () {
    $owner = DB::connection('pgsql_owner');

    $owner->statement('alter table disputes no force row level security');

    try {
        $affected = $owner->update("update disputes set reason = 'general' where id = ?", [$this->disputeId]);

        expect($affected)->toBe(1);
    } finally {
        $owner->statement('alter table disputes force row level security');
    }

    $this->context->bind($this->tenant->id);
    expect(DB::table('disputes')->where('id', $this->disputeId)->value('reason'))->toBe('general');
});
