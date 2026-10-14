<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;
use Tests\Concerns\CreatesBillingDocuments;

uses(CommitsToDatabase::class, CreatesBillingDocuments::class);

/**
 * PR #101 review, round 2 NIT: `DatabaseBillingCycleDocuments::windowRows()`
 * reads `finalized_at` and `period_end` with `Carbon::parse((string) $row->…)`
 * — and `Carbon::parse('')` is "now", silently, not an error. The
 * `billing_documents_finalized_consistently` CHECK never actually lets an
 * `open` document carry a null `finalized_at`, so this is a defensive guard
 * against a row the schema already refuses — which is exactly why building
 * one here needs the CHECK dropped first, on the owner connection, and
 * restored after.
 *
 * `CommitsToDatabase`, not `RefreshesSchema`: the constraint drop runs on the
 * owner connection, a real commit away from the application connection this
 * test reads through — the same reason `DisputeReasonBackfillTest` needs it.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha-'.Str::random(6), 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

afterEach(function () {
    $this->clearCommittedData();
});

it('egy hiányzó véglegesítési dátumon hangosan hibázik, nem csendben "most"-ra esik', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF', 'pgsql_owner');

    $owner = DB::connection('pgsql_owner');

    // Read back from the live schema, not copied here: a hand-written copy
    // goes stale the day a migration widens the CHECK again, and this
    // teardown would then silently narrow it for every later test.
    $definition = $owner->selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint
         where conname = 'billing_documents_finalized_consistently'
           and conrelid = 'billing_documents'::regclass"
    )->def;

    $owner->statement('alter table billing_documents drop constraint billing_documents_finalized_consistently');

    try {
        $owner->table('billing_documents')->where('id', $documentId)->update([
            'status' => 'open',
            'finalized_at' => null,
        ]);

        expect(fn () => app(BillingCycleDocuments::class)->openSubscriptionDocuments())
            ->toThrow(RuntimeException::class);
    } finally {
        // The bad row itself, first — restoring the CHECK while it still
        // stands would refuse the very constraint this teardown is trying
        // to put back.
        //
        // Its OWN inner `finally` (PR #101 review, round 2 NIT): without one,
        // a delete that itself throws skips the restore below and leaves the
        // schema with the CHECK still dropped for every later test — the
        // delete and the restore are two independent risks, and one failing
        // must not take the other down with it.
        try {
            $owner->table('billing_documents')->where('id', $documentId)->delete();
        } finally {
            $owner->statement("alter table billing_documents add constraint billing_documents_finalized_consistently {$definition}");
        }
    }
});
