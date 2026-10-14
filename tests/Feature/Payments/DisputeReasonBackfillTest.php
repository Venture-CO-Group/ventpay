<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
 * The last test runs the migration's OWN `backfill()` method — required
 * from its file, invoked through reflection (PR #91 review NIT b) — rather
 * than re-implementing its RLS-toggle mechanism inline. A hand-rolled copy
 * in the test would keep passing the day the real method's toggle-and-
 * restore sequence drifted from it; calling the actual private method
 * cannot drift, by construction.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha-'.Str::random(6), 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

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
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => DB::statement(
        "update disputes set reason = 'a-name-stripe-never-sent' where id = ?",
        [$this->disputeId]
    ))->toThrow(QueryException::class, 'disputes_reason_known');
});

it('a disputes ismert okot elfogad', function () {
    $this->context->bind($this->tenant->id, Mode::Test);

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
it('a migráció VALÓDI backfill()-je eltalálja az ismeretlen okú sort, és a CHECK-et sértetlenül hagyja maga után', function () {
    $owner = DB::connection('pgsql_owner');

    // A séma már a migrált állapotában áll — a `disputes_reason_known` CHECK
    // rajta van —, tehát egy ISMERETLEN `reason` sort csak úgy lehet a
    // táblára tenni, ahogy a migráció saját története is állt: a kényszer
    // ideiglenes eltávolításával, később ugyanazzal a kényszerrel visszatéve.
    $migration = require database_path('migrations/2026_11_01_100000_a_dispute_reason_is_a_domain_value.php');

    $listMethod = new ReflectionMethod($migration, 'knownReasonsList');
    $list = $listMethod->invoke($migration);

    $owner->statement('alter table disputes drop constraint disputes_reason_known');

    // A `backfill()` a `DB` facade-on át ír, ami a JELENLEGI ALAPÉRTELMEZETT
    // kapcsolatot kérdezi le — élesben ez a `migrate --database=pgsql_owner`
    // saját `usingConnection()` cseréje a Migrator belsejében, ami itt, egy
    // direkt `require` + reflection hívás mögött, nem fut le magától. Ugyanazt
    // a cserét végzi itt a teszt is — ez az, ami a hívást a VALÓDI, tulajdonosi
    // futtatással egyenértékűvé teszi, nem csak alakilag azonossá.
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');

    try {
        // Az owner kapcsolaton — nem az alkalmazás-szerepen, ami e pillanatban
        // nincs bérlőhöz kötve, tehát az RLS alatt nulla sort érne el.
        $owner->statement("update disputes set reason = 'a-name-stripe-never-sent' where id = ?", [$this->disputeId]);

        // A VALÓDI metódus, reflectionön át — nem egy másolat a FORCE
        // ki-be kapcsolásáról.
        $backfillMethod = new ReflectionMethod($migration, 'backfill');
        $backfillMethod->invoke($migration, $list);

        DB::setDefaultConnection($previousConnection);

        $this->context->bind($this->tenant->id, Mode::Test);
        expect(DB::table('disputes')->where('id', $this->disputeId)->value('reason'))->toBe('other');
        $this->context->forget();
    } finally {
        DB::setDefaultConnection($previousConnection);
        $owner->statement(
            "alter table disputes add constraint disputes_reason_known check (reason is null or reason in ({$list}))"
        );
    }
});
