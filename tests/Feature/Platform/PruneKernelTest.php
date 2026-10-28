<?php

declare(strict_types=1);

use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * The prune runs on the owner connection, in its own session, so it cannot see
 * rows written inside this test's transaction. The fixtures therefore go in
 * through the owner connection as well — and this test cleans up after itself,
 * because those rows are outside the rollback.
 */
beforeEach(function () {
    // Fixture rows the owner inserts belong to the test world (ADR 0004).
    DB::connection('pgsql_owner')->statement("select set_config('ventpay.livemode', 'false', false)");
    $this->context = app(TenantContext::class);

    $this->tenant = Tenant::on('pgsql_owner')->create([
        'slug' => 'prune-'.Str::random(6),
        'name' => 'Prune Kft.',
        'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id, Mode::Test);
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('tax_determinations')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('vies_checks')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('usage_reference_digests')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('usage_records')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('meters')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('dunning_processes')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('billing_documents')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('subscriptions')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('prices')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('plan_versions')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('plans')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('products')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('entitlement_snapshots')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('customers')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('outbox_events')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('reasons')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('step_up_challenges')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
});

it('a régi idempotencia-kulcsot törli, a friss lejártat még nem', function () {
    foreach ([['old', 200], ['recent', 1]] as [$key, $hoursAgo]) {
        $this->owner->table('idempotency_keys')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'idempotency_key' => $key,
            'operation' => 'POST v1/charges',
            'request_hash' => hash('sha256', 'body'),
            'response_status' => 201,
            // A stored response body carries customer data: this is why the
            // table needs an end, not only an expiry.
            'response_body' => '{"customer":"Kovács János"}',
            'completed_at' => now()->subHours($hoursAgo),
            'expires_at' => now()->subHours($hoursAgo),
            'created_at' => now()->subHours($hoursAgo),
            'updated_at' => now()->subHours($hoursAgo),
        ]);
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->pluck('idempotency_key')->all())
        ->toBe(['recent']);
});

it('a kiküldött outbox eseményt törli, a várakozót és a dead lettert nem', function () {
    $events = [
        ['delivered.long.ago', ['published_at' => now()->subDays(60)]],
        ['still.waiting', []],
        ['dead.lettered', ['dead_lettered_at' => now()->subDays(60)]],
    ];

    foreach ($events as [$name, $extra]) {
        $this->owner->table('outbox_events')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'payload' => '{}',
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ], $extra));
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    // Unfinished business is not rubbish: what is still waiting, and what has
    // been dead-lettered for an operator, both stay.
    expect($this->owner->table('outbox_events')->where('tenant_id', $this->tenant->id)->pluck('name')->sort()->values()->all())
        ->toBe(['dead.lettered', 'still.waiting']);
});

it('a --dry-run semmit nem töröl', function () {
    $this->owner->table('idempotency_keys')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'idempotency_key' => 'old',
        'operation' => 'POST v1/charges',
        'request_hash' => hash('sha256', 'body'),
        'expires_at' => now()->subYear(),
        'created_at' => now()->subYear(),
        'updated_at' => now()->subYear(),
    ]);

    $this->artisan('ventpay:prune-kernel', ['--dry-run' => true])->assertSuccessful();

    expect($this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->count())->toBe(1);
});

it('az alkalmazás role-ja nem törölhet ezekből a táblákból', function () {
    // The prune runs as the owner precisely so the request path never gets
    // DELETE: an audit-adjacent record the request path can remove is not a
    // record.
    foreach (['idempotency_keys', 'outbox_events', 'audit_logs', 'usage_records', 'webhook_deliveries', 'reasons'] as $table) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            [$table, 'delete']
        );

        expect($result->granted)->toBeFalse("A(z) {$table} táblán delete jog van");
    }
});

it('a lejárt jogosultság-pillanatképeket törli, a hatályosat megtartja', function () {
    // Owner-kapcsolaton törlő, az append-only grantot megkerülő művelet
    // személyes adaton, korrelált alsorlekérdezéssel — aminek mindkét irányban
    // van néma hibamódja: vagy minden ügyfél hatályos jogosultságát törli (a
    // rég rendezett ügyfél úgy néz ki, mintha soha nem lett volna semmije),
    // vagy nem töröl semmit, és a megőrzési szabály papír marad.
    $customer = (string) Str::uuid();

    $this->owner->table('customers')->insert([
        'id' => $customer,
        'tenant_id' => $this->tenant->id,
        'external_ref' => 'prune:'.Str::random(6),
        'name' => 'Megőrzés Kft.',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ([[1, 'full', 40], [2, 'read_only', 30], [3, 'full', 25], [4, 'full', 1]] as [$version, $access, $monthsAgo]) {
        $this->owner->table('entitlement_snapshots')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer,
            'version' => $version,
            'plan_key' => 'pro',
            'status' => 'active',
            'access' => $access,
            'features' => json_encode(['projects' => 50]),
            'etag' => str_repeat((string) $version, 64),
            'created_at' => now()->subMonths($monthsAgo),
            'updated_at' => now()->subMonths($monthsAgo),
        ]);
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    $kept = $this->owner->table('entitlement_snapshots')
        ->where('customer_id', $customer)
        ->orderBy('version')
        ->pluck('version')
        ->all();

    // A 24 hónapon túli, MEGHALADOTT sorok mennek; a legfrissebb marad, és a
    // 25 hónapos v3 is, mert az még a küszöbön belül van? Nem: 25 > 24, tehát
    // megy. Ami marad, az a hatályos v4.
    expect($kept)->toBe([4]);
});

it('a VISSZAVONT legfrissebb pillanatképet sem tartja meg örökre', function () {
    // Egy visszavont jogosultság nem „a hatályos jogosultság", hanem éppen
    // annak a hiánya — a plan és a korlátok örökre megőrzése azért, hogy
    // rögzítsük: az ügyfélnek nincs semmije.
    $customer = (string) Str::uuid();

    $this->owner->table('customers')->insert([
        'id' => $customer,
        'tenant_id' => $this->tenant->id,
        'external_ref' => 'prune-revoked:'.Str::random(6),
        'name' => 'Visszavont Kft.',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->owner->table('entitlement_snapshots')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer,
        'version' => 1,
        'plan_key' => null,
        'status' => 'canceled',
        'access' => 'revoked',
        'features' => json_encode(new stdClass),
        'etag' => str_repeat('a', 64),
        'created_at' => now()->subMonths(40),
        'updated_at' => now()->subMonths(40),
    ]);

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('entitlement_snapshots')->where('customer_id', $customer)->count())->toBe(0);
});

it('a KISZÁMLÁZOTT fogyasztás REFERENCIÁJÁT üríti, a sort meghagyja', function () {
    // A sorok egy harmadik fél saját batch-neveit viszik — a jelentők
    // felhasználónevet és címet is tesznek ilyen mezőbe —, és egy számlasor
    // mögötti bizonyítékok: akkor érnek véget, amikor az arról szóló vita.
    // A kiszámlázatlan viszont még be nem szedett pénz, a visszavont pedig egy
    // tévedés, amit valaki még magyarázhat.
    // A saját bizonylatát és előfizetését építi: egy skippelt teszt semmit nem
    // őriz, és ez a törlés pénz mögötti bizonyítékot visz el.
    $documentId = $this->createBillingDocument($this->tenant->id, connection: 'pgsql_owner');
    $subscriptionId = (string) $this->owner->table('billing_documents')
        ->where('id', $documentId)->value('subscription_id');

    $old = now()->subDays((int) config('ventpay.retention.usage_days') + 10);
    $digests = new ReferenceDigest;

    $this->owner->table('meters')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'key' => 'api_calls',
        'unit' => 'hívás',
        'aggregation' => 'sum',
        'created_at' => $old,
        'updated_at' => $old,
    ]);

    $rows = [
        ['ref' => 'regi-szamlazott', 'billed' => true, 'voided' => false],
        ['ref' => 'regi-szamlazatlan', 'billed' => false, 'voided' => false],
        ['ref' => 'regi-visszavont', 'billed' => false, 'voided' => true],
    ];

    foreach ($rows as $row) {
        $recordId = (string) Str::uuid();

        $this->owner->table('usage_records')->insert([
            'id' => $recordId,
            'tenant_id' => $this->tenant->id,
            'subscription_id' => $subscriptionId,
            'meter_key' => 'api_calls',
            'quantity' => 10,
            'occurred_at' => $old,
            'recorded_at' => $old,
            'reference' => $row['ref'],
            'billed_on_document_id' => $row['billed'] ? $documentId : null,
            'voided_at' => $row['voided'] ? $old : null,
            'void_reason_ref' => $row['voided'] ? (string) Str::uuid() : null,
        ]);

        // Az egyediséget a digest hordozza, nem a kitakarható referencia —
        // különben a kitakarás felszabadítaná a batch-et, és ugyanaz a
        // fogyasztás másodszor is kiszámlázódna. A VALÓDI konstrukcióval, nem
        // egy hasonló alakú értékkel: egy kézzel gyártott digest olyan sort ad,
        // amit az alkalmazás sosem talál meg újra.
        $this->owner->table('usage_reference_digests')->insert([
            'tenant_id' => $this->tenant->id,
            'meter_key' => 'api_calls',
            'digest_key_id' => $digests->currentKeyId(),
            'reference_digest' => $digests->of($this->tenant->id, 'api_calls', $row['ref']),
            'usage_record_id' => $recordId,
            'created_at' => $old,
        ]);
    }

    $this->artisan('ventpay:prune-kernel', ['--connection' => 'pgsql_owner'])->assertSuccessful();

    // A sorok MEGMARADNAK — a bizonyíték egy fiskális bizonylat mögött áll, és
    // évekig kell. Ami elmegy, az a jelentő saját batch-neve: a személyes adat
    // a MEZŐBEN van, nem a sorban.
    $references = $this->owner->table('usage_records')->pluck('reference', 'reference')->keys()->all();

    expect($this->owner->table('usage_records')->count())->toBe(3)
        ->and($references)->toContain('regi-szamlazatlan')
        ->and($references)->toContain('regi-visszavont')
        ->and($references)->not->toContain('regi-szamlazott');

    // A kiszámlázotté kiürítve, de egyedi maradt.
    expect($this->owner->table('usage_records')->where('reference', 'like', '[retention]%')->count())
        ->toBe(1);

    // ÉS EZ A LÉNYEG. A kitakarás után ugyanaz a batch újra befut — ez a
    // valódi eset, egy jelentő, ami hónapokkal később is újrapróbál. Ha az
    // egyediséget a most kiürített referencia hordozná, itt születne a
    // második sor, és ugyanaz a fogyasztás MÁSODSZOR is számlára kerülne.
    //
    // Az alkalmazás-kapcsolaton megy, mert a jelentés azon jön: a tulajdonos
    // véglegesített sorait látja, fordítva nem igaz — ezért nem volt ez a
    // teszt a `UsageApiTest`-ben megírható.
    $again = app(UsageRecords::class)->record(
        subscriptionId: $subscriptionId,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: $old,
        reference: 'regi-szamlazott',
    );

    expect($this->owner->table('usage_records')->count())->toBe(3)
        ->and((string) $this->owner->table('usage_records')->where('id', $again->id)->value('reference'))
        ->toStartWith('[retention]-');
});

it('a döntésre nem hivatkozó régi VIES-ellenőrzést törli; a hivatkozottat és a frisset nem (#47)', function () {
    $checks = [];

    foreach (['old-loose' => 200, 'old-cited' => 200, 'recent' => 10] as $name => $daysAgo) {
        $checks[$name] = (string) Str::uuid();
        $this->owner->table('vies_checks')->insert([
            'id' => $checks[$name], 'tenant_id' => $this->tenant->id, 'vat_number' => 'HU12345678', 'country' => 'HU',
            'requested_at' => now()->subDays($daysAgo), 'valid' => true,
            'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->owner->table('tax_determinations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'treatment' => 'domestic', 'rate_bps' => 0,
        'vies_check_id' => $checks['old-cited'], 'reference' => '', 'decided_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('vies_checks')->where('id', $checks['old-loose'])->exists())->toBeFalse()
        ->and($this->owner->table('vies_checks')->where('id', $checks['old-cited'])->exists())->toBeTrue()
        ->and($this->owner->table('vies_checks')->where('id', $checks['recent'])->exists())->toBeTrue();
});

it('a VIES-takarítás nem fut, ha a cache tovább tart; egyébként minden bérlőnél a saját menetében, hiba nélkül', function () {
    $other = Tenant::on('pgsql_owner')->create(['slug' => 'prune-masik-'.Str::random(4), 'name' => 'Másik', 'timezone' => 'Europe/Budapest']);
    $mine = (string) Str::uuid();
    $theirs = (string) Str::uuid();

    foreach ([[$mine, $this->tenant->id], [$theirs, $other->id]] as [$id, $tenantId]) {
        $this->context->runFor($tenantId, fn () => $this->owner->table('vies_checks')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'vat_number' => 'HU12345678', 'country' => 'HU',
            'requested_at' => now()->subDays(200), 'valid' => true, 'created_at' => now(), 'updated_at' => now(),
        ]), Mode::Test);
    }

    config()->set('ventpay.tax.vies_cache_days', 365);
    $this->artisan('ventpay:prune-kernel')->assertSuccessful()->expectsOutputToContain('are not pruned');

    expect($this->owner->table('vies_checks')->where('id', $mine)->exists())->toBeTrue();

    config()->set('ventpay.tax.vies_cache_days', 30);
    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('vies_checks')->where('id', $mine)->exists())->toBeFalse()
        ->and($this->owner->table('vies_checks')->where('id', $theirs)->exists())->toBeFalse();

    $this->owner->table('tenants')->where('id', $other->id)->delete();
});

it('a megőrzési időn túli indoklást TÖRLI, a frisset nem (HUMAN-QUEUE #72, #95 c)', function () {
    // Unlike a change note or an abandon reason, a `reasons` row has nothing
    // else worth keeping once its text is gone — so this is a DELETE, not a
    // cleared column, the same way a finished dunning process is.
    $old = (string) Str::uuid();
    $recent = (string) Str::uuid();

    foreach ([[$old, 800], [$recent, 10]] as [$id, $daysAgo]) {
        $this->owner->table('reasons')->insert([
            'id' => $id,
            'tenant_id' => $this->tenant->id,
            'subject_type' => 'dunning_process',
            'subject_id' => (string) Str::uuid(),
            'action' => 'dunning.rescheduled',
            'text' => 'Az ügyfél telefonált, új kártyát adott meg.',
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('reasons')->where('id', $old)->exists())->toBeFalse()
        ->and($this->owner->table('reasons')->where('id', $recent)->exists())->toBeTrue();
});

it('egy lezárt dunning-folyamat törlésekor a HOZZÁ TARTOZÓ indoklás is megy — akkor is, ha a saját megőrzési ideje még nem telt le', function () {
    // The owner's wording is "deleted together with the process" — not "no
    // later than its own 730-day window". A reason created the day the
    // process was overridden, and a `dunning_months` cutoff that lands a
    // day or two earlier than 730 days in some calendar, would otherwise
    // let this row outlive the very subject line it is about.
    $documentId = $this->createBillingDocument($this->tenant->id, connection: 'pgsql_owner');
    $processId = (string) Str::uuid();
    $started = now()->subMonths(30);
    $endedAt = now()->subMonths(25);

    $this->owner->table('dunning_processes')->insert([
        'id' => $processId,
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'subscription_id' => (string) $this->owner->table('billing_documents')->where('id', $documentId)->value('subscription_id'),
        'customer_id' => (string) $this->owner->table('billing_documents')->where('id', $documentId)->value('customer_id'),
        'state' => 'recovered',
        'attempts' => 1,
        'started_at' => $started,
        'ended_at' => $endedAt,
        'ended_reason' => 'paid',
        'created_at' => $started,
        'updated_at' => $endedAt,
    ]);

    $reasonId = (string) Str::uuid();
    $this->owner->table('reasons')->insert([
        'id' => $reasonId,
        'tenant_id' => $this->tenant->id,
        'subject_type' => 'dunning_process',
        'subject_id' => $processId,
        'action' => 'dunning.rescheduled',
        'text' => 'Az ügyfél telefonált, új kártyát adott meg.',
        // Freshly written — well within its own 730-day window — but the
        // PROCESS it is about is old enough to be purged this run.
        'created_at' => now()->subDay(),
    ]);

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('dunning_processes')->where('id', $processId)->exists())->toBeFalse()
        ->and($this->owner->table('reasons')->where('id', $reasonId)->exists())->toBeFalse();
});

it('egy MÉG AKTÍV dunning-folyamat indoklását nem nyúlja, a sajátján belül', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, connection: 'pgsql_owner');
    $processId = (string) Str::uuid();

    $this->owner->table('dunning_processes')->insert([
        'id' => $processId,
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'subscription_id' => (string) $this->owner->table('billing_documents')->where('id', $documentId)->value('subscription_id'),
        'customer_id' => (string) $this->owner->table('billing_documents')->where('id', $documentId)->value('customer_id'),
        'state' => 'active',
        'attempts' => 1,
        'started_at' => now()->subDays(5),
        'next_attempt_at' => now()->addDay(),
        'ended_at' => null,
        'created_at' => now()->subDays(5),
        'updated_at' => now()->subDays(5),
    ]);

    $reasonId = (string) Str::uuid();
    $this->owner->table('reasons')->insert([
        'id' => $reasonId,
        'tenant_id' => $this->tenant->id,
        'subject_type' => 'dunning_process',
        'subject_id' => $processId,
        'action' => 'dunning.rescheduled',
        'text' => 'Fizetésnap után próbáljuk újra.',
        'created_at' => now()->subDay(),
    ]);

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('dunning_processes')->where('id', $processId)->exists())->toBeTrue()
        ->and($this->owner->table('reasons')->where('id', $reasonId)->exists())->toBeTrue();
});

it('a --dry-run az indoklásokat sem törli', function () {
    $id = (string) Str::uuid();

    $this->owner->table('reasons')->insert([
        'id' => $id,
        'tenant_id' => $this->tenant->id,
        'subject_type' => 'gateway_account',
        'subject_id' => (string) Str::uuid(),
        'action' => 'gateway_account.new_charges_stopped',
        'text' => 'Karbantartás.',
        'created_at' => now()->subDays(800),
    ]);

    $this->artisan('ventpay:prune-kernel', ['--dry-run' => true])->assertSuccessful();

    expect($this->owner->table('reasons')->where('id', $id)->exists())->toBeTrue();
});

it('a 90 napnál régebbi step-up challenge-et törli, a frisset nem — és a dry-run megszámolja (ADR 0005)', function () {
    foreach ([['old', 91], ['recent', 10]] as [$label, $daysAgo]) {
        $this->owner->table('step_up_challenges')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'livemode' => false, 'sso_sub' => 'sso-'.$label,
            'operation' => 'payment.refund', 'idempotency_key_hash' => hash('sha256', $label), 'body_hash' => hash('sha256', 'b'),
            'state' => 'expired', 'expires_at' => now()->subDays($daysAgo), 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->artisan('ventpay:prune-kernel', ['--dry-run' => true])->assertSuccessful();
    expect($this->owner->table('step_up_challenges')->where('tenant_id', $this->tenant->id)->count())->toBe(2);

    $this->artisan('ventpay:prune-kernel')->expectsOutputToContain('1 step-up challenge(s)')->assertSuccessful();

    expect($this->owner->table('step_up_challenges')->where('tenant_id', $this->tenant->id)->pluck('sso_sub')->all())->toBe(['sso-recent']);
});
