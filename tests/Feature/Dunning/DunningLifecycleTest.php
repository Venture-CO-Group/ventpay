<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 15: a sikertelen fizetés nem vége, hanem folyamat kezdete.
 *
 * A fokozatosság szándékos. Az azonnali kizárás visszaszerezhetetlenné teszi az
 * ügyfelet, a végtelen türelem pedig ingyen szolgáltatás — és a kettő között a
 * hibakód dönti el, hogy egyáltalán van-e értelme újra kérdezni.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00+02:00'));

    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
    // A valódi címzett a Customers modulból jön (M6 ventMail-élesítés): a
    // legtöbb itteni teszt a levélküldés TÉNYÉT méri, nem a felbontást — a
    // fixtúra ügyfelének ezért van e-mailje, mint minden valódi ügyfélnek.
    // Az egy teszt, ami a hiányzó cím ágát méri, saját maga törli.
    DB::table('customers')->where('id', $this->customerId)->update(['email' => 'anna@example.test']);

    $this->dunning = app(DunningProcesses::class);
});

afterEach(fn () => Carbon::setTestNow());

function dunning_failure(string $documentId, string $code): OutboxEvent
{
    /** @var object{customer_id: string, subscription_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $documentId)->first();

    return new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => $code,
    ], (string) Str::uuid(), test()->tenant->id);
}

it('az újrapróbálható hiba FOLYAMATOT nyit, ütemezett következő kísérlettel', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    /** @var object{state: string, attempts: int, next_attempt_at: string, last_failure_code: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process)->not->toBeNull()
        ->and($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(0)
        ->and($process->last_failure_code)->toBe('insufficient_funds')
        // Hétfő + 1 nap = kedd.
        ->and(Carbon::parse($process->next_attempt_at)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-05-05');
});

it('a dunning.started EGYSZER megy ki folyamatonként — az újrapróbálás bukása nem indít új folyamatot', function () {
    // Az E2E-ben (2026-10-14) a 0341-es kártya első napi újrapróbálása után
    // a dunning.started másodszor is kiment ugyanarra a folyamatra: a fogyasztó
    // app (ventMail) „sikertelen fizetés" levelet küld rá — kétszer.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    Carbon::setTestNow(Carbon::parse('2026-05-05T08:00:00+02:00'));
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    expect(DB::table('dunning_processes')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'dunning.started')->count())->toBe(1)
        // A folyamat ettől még halad: a következő kísérlet a második bukás utáni lépcső.
        ->and(DB::table('dunning_processes')->value('state'))->toBe('active');
});

it('a LOPOTT kártya nem nyit ütemtervet, és a fizetési mód megy', function () {
    $detached = [];

    // A leválasztandó kártya a BUKOTT fizetésé, nem „az ügyfél aktuálisa": a
    // kettő pont akkor tér el, amikor számít.
    $paymentId = (string) Str::uuid();
    $methodId = (string) Str::uuid();

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('find')->andReturn(new PaymentRef(
        id: $paymentId,
        billingDocumentId: $this->documentId,
        customerId: (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id'),
        state: PaymentState::Failed,
        amount: Money::of(12_700, new Currency('HUF', 0)),
        paymentMethodId: $methodId,
    ));
    $payments->shouldReceive('detachPaymentMethod')->andReturnUsing(function (string $id, string $reason) use (&$detached): void {
        $detached[] = $reason;
    });
    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);

    Event::dispatch(dunning_failure($this->documentId, 'card_stolen'));

    expect($detached)->toBe(['card_stolen']);

    /** @var object{state: string, ended_reason: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('card_stolen')
        // Nulla kísérlet: az ismételt próbálkozást a kibocsátó csalásként olvassa.
        ->and($process->next_attempt_at)->toBeNull();
});

it('az ERŐS HITELESÍTÉS az ügyfélre vár — nem próbál újra némán', function () {
    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    /** @var object{state: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('awaiting_customer')
        ->and($process->next_attempt_at)->toBeNull();
});

it('az ügyfélre váró folyamatról ÉRTESÍTÉS megy — a ventMail gazdáján keresztül, a VALÓDI címre', function () {
    // Nem saját levélküldés: a döntést rögzítjük, a küldést a ventMail végzi.
    // Amíg nem él, a null mailer logol — de az ITT mérendő tény az, hogy a
    // dunning egyáltalán értesítést kér, a Customers modulból feloldott
    // valódi e-mail címre — nem a korábbi 'customer:<id>' helyőrzőre.
    $sent = [];

    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
        $sent[] = $message;
    });
    app()->instance(Mailer::class, $mailer);
    // A folyamat a konstruktorában kapja a mailert, és a beforeEach már
    // feloldotta egyszer — a kötés csere után újra kell kérni.
    app()->forgetInstance(DunningProcesses::class);

    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->template)->toBe('ventpay.dunning.customer_action_required')
        ->and($sent[0]->to)->toBe('anna@example.test');
});

it('e-mail nélküli ügyfélnek nem megy levélsor — csak Log::warning, id-kkal, a mailer meg sem szólal', function () {
    DB::table('customers')->where('id', $this->customerId)->update(['email' => null]);

    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldNotReceive('send');
    app()->instance(Mailer::class, $mailer);
    app()->forgetInstance(DunningProcesses::class);

    Log::spy();

    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context = []): bool {
            return array_key_exists('dunning_process_id', $context)
                && array_key_exists('customer_id', $context)
                // Sem a kontextus, sem az üzenet nem hordozhat e-mail címet
                // — épp azért van log, mert nincs hova küldeni.
                && ! str_contains($message.json_encode($context, JSON_THROW_ON_ERROR), '@');
        });

    // A döntés — hogy a folyamat ügyfélre vár — a hiányzó cím ellenére is áll:
    // a levél hiánya nem írja át a dunning állapotát.
    expect(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');
});

it('UGYANARRA a bizonylatra nem nyit második folyamatot', function () {
    // Két ütemterv egy számlára két terhelés, amibe a vevő nem egyezett bele.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    Event::dispatch(dunning_failure($this->documentId, 'declined'));

    expect(DB::table('dunning_processes')->count())->toBe(1)
        ->and(DB::table('dunning_processes')->value('last_failure_code'))->toBe('declined');
});

it('a SIKERES fizetés lezárja a folyamatot', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    /** @var object{state: string, ended_reason: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('recovered')
        ->and($process->ended_reason)->toBe('paid')
        ->and($process->next_attempt_at)->toBeNull();
});

it('a lezárt folyamatot egy újabb hiba nem támasztja fel', function () {
    // Egy rendezett számlára érkező késői hibaesemény — például egy
    // újrajátszott webhook — nem indíthat új követelést.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    Event::dispatch(dunning_failure($this->documentId, 'declined'));

    expect(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('a nem könyvelendő esemény nem nyit folyamatot', function () {
    Event::dispatch(new OutboxEvent('subscription.created', ['subscription_id' => 's-1'], (string) Str::uuid(), $this->tenant->id));

    expect(DB::table('dunning_processes')->count())->toBe(0);
});

it('a kísérlet-sorok append-only-k', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    $processId = (string) DB::table('dunning_processes')->value('id');

    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'dunning_process_id' => $processId,
        'attempt' => 1,
        'scheduled_for' => now(),
        'attempted_at' => now(),
        'outcome' => 'failed',
        'failure_code' => 'insufficient_funds',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('dunning_attempts')->update(['outcome' => 'succeeded']))
        ->toThrow(QueryException::class);
});

it('a leírás MÁSODSZORRA nem ír második tételt', function () {
    // A kontraktus idempotenciát ígér, és a behajtási passz megismételhető.
    // Ha a második hívás dobna, egy hétköznapi újrafuttatás bukna el rajta;
    // ha új eseményt írna, a ledger kétszer írná le ugyanazt a követelést.
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'status' => 'open',
        'finalized_at' => now(),
    ]);

    $documents = app(BillingDocuments::class);

    $documents->writeOff($this->documentId, 'teszt');
    $documents->writeOff($this->documentId, 'teszt');

    expect(DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->count())->toBe(1)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('uncollectible');
});

it('az ÜTKÖZŐ kísérlet-sor nem viszi magával a futást', function () {
    // Két átfedő passz ugyanazt a sort próbálja megírni. Az egyedi index dönt;
    // a vesztes nem dobhat tovább, különben a tenant egész passza elhasal egy
    // ütközésen, ami helyesen zárult le. Valódi párhuzamosságot a tesztkészlet
    // tranzakciója nem enged, ezért az azonosítót ütköztetjük — ugyanaz a
    // kivétel, ugyanaz az ág.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    $processId = (string) DB::table('dunning_processes')->value('id');
    $rowId = (string) Str::uuid();

    DB::table('dunning_attempts')->insert([
        'id' => $rowId,
        'tenant_id' => $this->tenant->id,
        'dunning_process_id' => $processId,
        'attempt' => 1,
        'scheduled_for' => now(),
        'attempted_at' => now(),
        'outcome' => 'failed',
        'failure_code' => 'insufficient_funds',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Str::createUuidsUsing(fn () => Uuid::fromString($rowId));

    try {
        app(DunningProcesses::class)->recordAttempt($processId, 'failed', 'insufficient_funds');
    } finally {
        Str::createUuidsNormally();
    }

    expect(DB::table('dunning_attempts')->count())->toBe(1)
        // És a folyamat nem lépett: a vesztes nem számol el semmit.
        ->and((int) DB::table('dunning_processes')->value('attempts'))->toBe(0);
});

/*
 * A megőrzés (`ventpay.retention.dunning_months`) és a hozzá tartozó törlés a
 * `ventpay:prune-kernel` parancsban él, és szándékosan az OWNER kapcsolaton fut:
 * a `dunning_attempts` az alkalmazás számára append-only, tehát a törlésnek a
 * tulajdonos az egyetlen útja. Emiatt ez a fájl nem tudja megmérni — a prune
 * saját session-je nem látja a teszt tranzakciójában írt sorokat. A parancs
 * fixture-ei a `tests/Feature/Platform/PruneKernelTest.php`-ban élnek, az
 * owner-kapcsolaton, saját takarítással; a konfigurációs kulcs meglétét pedig a
 * `ConfigurationKeysExistTest` őrzi, mert a parancs olvassa.
 */

it('az ügyfélre váró RÉGI folyamat új hibája nem múltbeli időpontot kap — nem terhel azonnal, és hétvégén sem', function () {
    // Monday: the card needs the customer. The process waits.
    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));
    expect(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');

    // Three weeks later, a Saturday, a retryable failure arrives. The first
    // rung counted from the start (Tuesday, 05-05) is long past: stored as
    // such, the next pass would charge at once — on a weekend, around
    // `business_hours_only`.
    Carbon::setTestNow(Carbon::parse('2026-05-23T09:00:00+02:00'));
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->setTimezone('Europe/Budapest');

    expect(DB::table('dunning_processes')->value('state'))->toBe('active')
        ->and($next->greaterThan(Carbon::now()))->toBeTrue()
        ->and($next->isWeekend())->toBeFalse()
        // The next business morning: Monday 05-25, at the attempt hour.
        ->and($next->format('Y-m-d H:i'))->toBe('2026-05-25 10:00');
});

it('munkaidő-kötés nélkül a legközelebbi kísérleti óra jön, akár aznap', function () {
    config()->set('ventpay.dunning.business_hours_only', false);

    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));

    Carbon::setTestNow(Carbon::parse('2026-05-23T09:00:00+02:00'));
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->setTimezone('Europe/Budapest');

    expect($next->format('Y-m-d H:i'))->toBe('2026-05-23 10:00');
});

it('a kísérlet-sor és a folyamat frissítése EGYÜTT íródik — félúton megszakadva egyik sem marad', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');

    // The write after the attempt row fails. Committed on its own, the row
    // would stand while `attempts` and `next_attempt_at` did not move: the
    // next pass sees the process due again and asks the card once more,
    // off the schedule.
    $armed = true;
    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_starts_with($query->sql, 'update "dunning_processes"')) {
            $armed = false;
            throw new RuntimeException('interrupted between the attempt row and the process');
        }
    });

    expect(fn () => $this->dunning->recordAttempt($processId, 'failed', 'insufficient_funds', (string) Str::uuid()))
        ->toThrow(RuntimeException::class);

    expect(DB::table('dunning_attempts')->where('dunning_process_id', $processId)->count())->toBe(0)
        ->and((int) DB::table('dunning_processes')->where('id', $processId)->value('attempts'))->toBe(0);
});

it('visszagurult kísérletről nem megy levél — az értesítés a commit UTÁN indul', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');

    $sent = [];
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
        $sent[] = $message->template;
    });
    app()->instance(Mailer::class, $mailer);
    app()->forgetInstance(DunningProcesses::class);
    $dunning = app(DunningProcesses::class);

    // `skipped` parks the process on the customer and asks them to act —
    // inside a caller's transaction that then rolls back (an event listener,
    // a batch). A mail about a state that no longer exists tells the customer
    // something that is not true.
    try {
        DB::transaction(function () use ($dunning, $processId): void {
            $dunning->recordAttempt($processId, 'skipped');

            throw new RuntimeException('the caller rolls back');
        });
    } catch (RuntimeException) {
    }

    expect($sent)->toBe([])
        ->and(DB::table('dunning_processes')->where('id', $processId)->value('state'))->toBe('active');
});

it('a sikertelen kísérlet UTÁNI fok sem kerülhet a múltba — egy újraindított régi folyamaton sem', function () {
    Event::dispatch(dunning_failure($this->documentId, 'authentication_required'));
    Carbon::setTestNow(Carbon::parse('2026-05-23T09:00:00+02:00'));
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');

    // Monday 10:00, the clamped first rung is tried and declined. Rung two,
    // counted from the start, would be 05-07: charged again at the next
    // hourly pass, and the whole schedule spent in an afternoon.
    Carbon::setTestNow(Carbon::parse('2026-05-25T10:00:00+02:00'));
    $this->dunning->recordAttempt($processId, 'failed', 'insufficient_funds', (string) Str::uuid());

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    expect($next->greaterThan(Carbon::now()))->toBeTrue()
        ->and($next->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i'))->toBe('2026-05-26 10:00');
});

it('egy átfedő futás a zár után félreáll, ha a folyamatot közben már továbbléptették — nem éget el még egy fokot', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');
    $seen = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    Carbon::setTestNow(Carbon::parse('2026-05-05T10:00:00+02:00'));

    // Both passes saw the same due process. The first records its attempt.
    $this->dunning->recordAttempt($processId, 'failed', 'insufficient_funds', (string) Str::uuid(), $seen);
    // The second arrives after it, with the moment it saw — now stale.
    $this->dunning->recordAttempt($processId, 'failed', 'insufficient_funds', (string) Str::uuid(), $seen);

    expect(DB::table('dunning_attempts')->where('dunning_process_id', $processId)->count())->toBe(1)
        ->and((int) DB::table('dunning_processes')->where('id', $processId)->value('attempts'))->toBe(1);
});

it('a saját tranzakciója után a skipped ág TÉNYLEG elküldi a levelet', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');

    $sent = [];
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
        $sent[] = $message->template;
    });
    app()->instance(Mailer::class, $mailer);
    app()->forgetInstance(DunningProcesses::class);

    app(DunningProcesses::class)->recordAttempt($processId, 'skipped');

    expect($sent)->toBe(['ventpay.dunning.customer_action_required']);
});

it('NIT: a "skipped" és a "failed" ág idempotencia-kulcsa MÁS névtérben van, még ha a számuk egyezik is', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');

    $sent = [];
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
        $sent[] = $message;
    });
    app()->instance(Mailer::class, $mailer);
    app()->forgetInstance(DunningProcesses::class);
    $dunning = app(DunningProcesses::class);

    // A "skipped" ág a kísérlet-sor SAJÁT sorszámát írja a kulcsba — ez az
    // első kísérlet-sor, tehát 1.
    $dunning->recordAttempt($processId, 'skipped');

    // Az ügyfél helyrehozza a kártyát: egy újrapróbálható hiba visszaviszi
    // a folyamatot active-ba, kérdezés nélkül.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));

    // Egy fel NEM oldható kódú kísérlet: a folyamat SAJÁT attempts száma —
    // ami a "failed" ág kulcsába kerül — épp EZEN a hívláson lép 0-ról
    // 1-re, mielőtt a recordFailure() elágazás az AskCustomer döntést
    // meghozná. Névtér nélkül ugyanaz a szám ("1") ugyanaz a kulcs lenne,
    // mint a fenti "skipped" kísérleté — a második levél csendben elnyelődne.
    $dunning->recordAttempt($processId, 'failed', 'authentication_required', (string) Str::uuid());

    expect($sent)->toHaveCount(2);

    $keys = array_map(fn (MailMessage $message): ?string => $message->idempotencyKey, $sent);
    sort($keys);

    expect($keys)->toBe(["dunning:{$processId}:failed:1", "dunning:{$processId}:skipped:1"]);
});

it('ha a relay a payment.failed-et a kísérlet rögzítése ELŐTT hozza, a kísérlet akkor is rögzül — egyszer', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $processId = (string) DB::table('dunning_processes')->value('id');
    $seen = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    Carbon::setTestNow(Carbon::parse('2026-05-05T10:00:00+02:00'));

    // The charge failed; its `payment.failed` reaches the listener first and
    // moves `next_attempt_at`. The attempt that did happen must still be
    // written, and only once.
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $this->dunning->recordAttempt($processId, 'failed', 'insufficient_funds', (string) Str::uuid(), $seen);

    expect(DB::table('dunning_attempts')->where('dunning_process_id', $processId)->count())->toBe(1)
        ->and(Carbon::parse((string) DB::table('dunning_attempts')->where('dunning_process_id', $processId)->value('scheduled_for'))->equalTo($seen))->toBeTrue()
        ->and((int) DB::table('dunning_processes')->where('id', $processId)->value('attempts'))->toBe(1);
});

it('egy péntek esti halasztás vagy ütközés nem esik hétvégére — hétfő reggel jön (c-3d0 (b))', function (string $outcome) {
    config()->set('ventpay.dunning.business_hours_only', true);
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $process = DB::table('dunning_processes')->first();

    // Péntek 23:30 Budapesten: egy óra (vagy hat) múlva szombat.
    Carbon::setTestNow(Carbon::parse('2026-05-08T23:30:00+02:00'));
    $this->dunning->recordAttempt((string) $process->id, $outcome, scheduledFor: Carbon::parse((string) $process->next_attempt_at));

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->setTimezone('Europe/Budapest');

    expect($next->toDateTimeString())->toBe('2026-05-11 10:00:00');
})->with(['deferred', 'conflicted']);

it('a rögzítés megmondja, ő írta-e a kísérletet — egy már rögzített pillanatnál nem', function () {
    Event::dispatch(dunning_failure($this->documentId, 'insufficient_funds'));
    $process = DB::table('dunning_processes')->first();
    $moment = Carbon::parse((string) $process->next_attempt_at);

    expect($this->dunning->recordAttempt((string) $process->id, 'failed', 'insufficient_funds', null, $moment))->toBeTrue()
        ->and($this->dunning->recordAttempt((string) $process->id, 'failed', 'insufficient_funds', null, $moment))->toBeFalse();
});
