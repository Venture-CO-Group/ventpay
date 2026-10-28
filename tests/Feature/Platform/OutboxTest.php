<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->outbox = app(Outbox::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

it('az eseményt sorba írja, nem küldi el azonnal', function () {
    Event::fake();

    $this->outbox->record(new OutboxEvent('subscription.created', ['subscription_id' => 'sub_1']));

    /** @var object{name: string, payload: string, published_at: ?string, trace_id: ?string} $row */
    $row = DB::table('outbox_events')->first();

    expect($row->name)->toBe('subscription.created')
        ->and(json_decode((string) $row->payload, true))->toBe(['subscription_id' => 'sub_1'])
        ->and($row->published_at)->toBeNull()
        ->and($row->trace_id)->not->toBeNull();

    Event::assertNothingDispatched();
});

it('az esemény és az állapotváltozás egy tranzakcióban él', function () {
    // Ez az outbox egyetlen indoka: nincs olyan pillanat, amikor az esemény
    // elment, de az állapot nem — vagy fordítva.
    try {
        DB::transaction(function (): void {
            Tenant::create(['slug' => 'gamma', 'name' => 'Gamma', 'timezone' => 'UTC']);

            $this->outbox->record(new OutboxEvent('tenant.created', ['slug' => 'gamma']));

            throw new RuntimeException('valami elhasalt a művelet végén');
        });
    } catch (RuntimeException) {
        // szándékos
    }

    expect(DB::table('outbox_events')->count())->toBe(0)
        ->and(Tenant::query()->where('slug', 'gamma')->exists())->toBeFalse();
});

/*
 * A relay MECHANIKÁJÁRÓL szóló tesztek szándékosan olyan eseményneveket
 * használnak, amiket a ledger nem képez le. Egy `payment.succeeded` ma már
 * könyvelési esemény: a hiányos payload — ami itt csak helykitöltő — a
 * ledgeren áll meg, és a kézbesítés hibájáról szóló teszt a könyvelés hibáját
 * mérné.
 */
it('a relay kiküldi a nem publikált eseményeket', function () {
    Event::fake();

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));
    $this->outbox->record(new OutboxEvent('payment.canceled', ['id' => 'pay_2']));

    app(RelayOutbox::class)->handle();

    Event::assertDispatchedTimes(OutboxEvent::class, 2);

    expect(DB::table('outbox_events')->whereNull('published_at')->count())->toBe(0);
});

it('kétszer futtatva egyszer küld', function () {
    Event::fake();

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));

    app(RelayOutbox::class)->handle();
    app(RelayOutbox::class)->handle();

    Event::assertDispatchedTimes(OutboxEvent::class, 1);
});

it('a kiküldött eseményt nem küldi újra akkor sem, ha új esemény jön', function () {
    Event::fake();

    $this->outbox->record(new OutboxEvent('first.event', []));
    app(RelayOutbox::class)->handle();

    $this->outbox->record(new OutboxEvent('second.event', []));
    app(RelayOutbox::class)->handle();

    Event::assertDispatchedTimes(OutboxEvent::class, 2);
});

it('az eseményeket keletkezési sorrendben küldi', function () {
    $dispatched = [];
    Event::listen(OutboxEvent::class, function (OutboxEvent $event) use (&$dispatched): void {
        $dispatched[] = $event->name;
    });

    $this->outbox->record(new OutboxEvent('first.event', []));
    $this->outbox->record(new OutboxEvent('second.event', []));
    $this->outbox->record(new OutboxEvent('third.event', []));

    app(RelayOutbox::class)->handle();

    expect($dispatched)->toBe(['first.event', 'second.event', 'third.event']);
});

it('a kézbesítés hibája nem veszíti el az eseményt', function () {
    Event::listen(OutboxEvent::class, function (): void {
        throw new RuntimeException('a fogyasztó elhasalt');
    });

    app(RelayOutbox::class)->handle();
    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));
    app(RelayOutbox::class)->handle();

    /** @var object{published_at: ?string, attempts: int, last_error_type: ?string, available_at: ?string} $row */
    $row = DB::table('outbox_events')->first();

    expect($row->published_at)->toBeNull()
        ->and((int) $row->attempts)->toBe(1)
        // A kivétel osztálya, nem az üzenete: egy QueryException üzenete a
        // teljes SQL-t hordozza a behelyettesített kötésekkel.
        ->and($row->last_error_type)->toBe(RuntimeException::class)
        // A következő kísérlet a spec 19.2 ütemterve szerint van beütemezve.
        ->and($row->available_at)->not->toBeNull();
});

it('a hibaüzenet nem kerül a tenant táblájába', function () {
    Event::listen(OutboxEvent::class, function (): void {
        throw new RuntimeException('insert into customers (name) values (Kovács János, 12345678-1-42)');
    });

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));
    app(RelayOutbox::class)->handle();

    $columns = array_map(
        fn (object $c): string => (string) $c->column_name,
        DB::select(
            "select column_name from information_schema.columns
             where table_schema = 'public' and table_name = 'outbox_events'"
        )
    );

    expect($columns)->not->toContain('last_error');

    foreach (DB::table('outbox_events')->get() as $row) {
        expect((string) json_encode($row))->not->toContain('Kovács')
            ->and((string) json_encode($row))->not->toContain('12345678');
    }
});

it('a kimerült ütemterv dead letterbe teszi az eseményt, nem próbálja örökké', function () {
    Event::listen(OutboxEvent::class, function (): void {
        throw new RuntimeException('a fogyasztó tartósan elhasal');
    });

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));

    /** @var list<int> $schedule */
    $schedule = config('ventpay.outbox.retry_minutes');

    foreach ($schedule as $index => $minutes) {
        app(RelayOutbox::class)->handle();

        // A következő kísérlet ideje eljött.
        DB::table('outbox_events')->update(['available_at' => now()->subMinute()]);

        expect(DB::table('outbox_events')->value('attempts'))->toBe($index + 1);
    }

    // Az utolsó kísérlet után dead letter, és a relay többé nem nyúl hozzá.
    app(RelayOutbox::class)->handle();

    /** @var object{dead_lettered_at: ?string, attempts: int} $row */
    $row = DB::table('outbox_events')->first();

    expect($row->dead_lettered_at)->not->toBeNull();

    $attemptsAtDeadLetter = (int) $row->attempts;
    app(RelayOutbox::class)->handle();

    expect((int) DB::table('outbox_events')->value('attempts'))->toBe($attemptsAtDeadLetter);
});

it('#94 (c): a dead letter riaszt (név és sor, payload nélkül), és a ventpay:replay-outbox visszaadja a relaynek', function () {
    $raised = [];
    app()->instance(OperatorAlerts::class, new class($raised) implements OperatorAlerts
    {
        public function __construct(private array &$raised) {}

        public function raise(OperatorAlert $alert): void
        {
            $this->raised[] = $alert;
        }
    });

    $failing = true;
    Event::listen(OutboxEvent::class, function () use (&$failing): void {
        if ($failing) {
            throw new RuntimeException('a fogyasztó tartósan elhasal');
        }
    });

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));
    $id = (string) DB::table('outbox_events')->value('id');

    foreach (config('ventpay.outbox.retry_minutes') as $ignored) {
        app(RelayOutbox::class)->handle();
        DB::table('outbox_events')->update(['available_at' => now()->subMinute()]);
    }
    app(RelayOutbox::class)->handle();

    expect($raised)->toHaveCount(1)
        ->and($raised[0]->kind)->toBe(OperatorAlert::OUTBOX_DEAD_LETTER)
        ->and($raised[0]->name)->toBe('payment.failed')
        ->and($raised[0]->reference)->toBe($id)
        ->and($raised[0]->tenantId)->toBe($this->tenant->id)
        ->and($raised[0]->mode)->toBe('test');

    $this->artisan('ventpay:replay-outbox', ['tenant' => $this->tenant->id])->expectsOutputToContain($id)->assertSuccessful();

    $failing = false;
    $this->artisan('ventpay:replay-outbox', ['tenant' => $this->tenant->id, 'event' => $id])->assertSuccessful();
    app(RelayOutbox::class)->handle();

    expect(DB::table('outbox_events')->where('id', $id)->value('published_at'))->not->toBeNull()
        ->and(DB::table('outbox_events')->where('id', $id)->value('dead_lettered_at'))->toBeNull()
        // Ki és mikor küldte vissza: auditban, a payload nélkül.
        ->and(DB::table('audit_logs')->where('action', 'outbox_event.replayed')->where('resource_id', $id)->count())->toBe(1);

    // Ami nem dead letter, azt nem adja vissza.
    $this->artisan('ventpay:replay-outbox', ['tenant' => $this->tenant->id, 'event' => $id])->assertFailed();
});

it('egy mérgezett esemény nem állítja meg a többi tenant kézbesítését', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->outbox->record(new OutboxEvent('alpha.poisoned', []));
    $this->context->runFor($beta->id, fn () => $this->outbox->record(new OutboxEvent('beta.healthy', [])), Mode::Test);

    $delivered = [];
    Event::listen(OutboxEvent::class, function (OutboxEvent $event) use (&$delivered): void {
        if ($event->name === 'alpha.poisoned') {
            throw new RuntimeException('ez az esemény mindig elhasal');
        }

        $delivered[] = $event->name;
    });

    app(RelayOutbox::class)->handle();

    expect($delivered)->toBe(['beta.healthy']);
});

it('két egyidejű relay ugyanazt az eseményt nem küldi kétszer', function () {
    // A sor a dispatch ELŐTT van igényelve, feltételes UPDATE-tel: aki az
    // UPDATE-et megnyeri, azé az esemény. Egy szálon ezt reentráns
    // listenerrel lehet kimérni.
    $dispatched = 0;

    Event::listen(OutboxEvent::class, function () use (&$dispatched): void {
        $dispatched++;

        if ($dispatched === 1) {
            // A "másik relay" épp most indul, miközben az első a dispatch-ben áll.
            app(RelayOutbox::class)->handle();
        }
    });

    $this->outbox->record(new OutboxEvent('payment.failed', ['payment_id' => 'pay_1']));

    app(RelayOutbox::class)->handle();

    expect($dispatched)->toBe(1);
});

it('tenant kötés nélkül nem ír eseményt', function () {
    $this->context->forget();

    expect(fn () => $this->outbox->record(new OutboxEvent('a.b', [])))
        ->toThrow(TenantContextMissing::class);
});

it('a relay a saját tenantjában küld, nem összekeverve', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->outbox->record(new OutboxEvent('alpha.event', []));
    $this->context->runFor($beta->id, fn () => $this->outbox->record(new OutboxEvent('beta.event', [])), Mode::Test);

    $tenants = [];
    Event::listen(OutboxEvent::class, function (OutboxEvent $event) use (&$tenants): void {
        $tenants[$event->name] = app(TenantContext::class)->id();
    });

    app(RelayOutbox::class)->handle();

    expect($tenants['alpha.event'])->toBe($this->tenant->id)
        ->and($tenants['beta.event'])->toBe($beta->id);
});
