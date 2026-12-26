<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\DocumentLinks\DocumentCustomerNotice;
use App\Modules\Dunning\Domain\DunningCustomerNotice;
use App\Modules\Platform\Application\Mail\SendVentMailMessage;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Mail\MailMisconfigured;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Domain\Mail\MailTemporarilyUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Mail\VentMailMailer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * ventMail élesítve (M6 `feat/m6-ventmail`): `VentMailMailer` a
 * `mail_dispatches` sorba ír, a `SendVentMailMessage` job pedig innen küld —
 * a kettő közötti szerződés a `ventpay.mail.ventmail.*` konfiguráción és a
 * ventMail `docs/openapi/ventmail-v1.yaml`-ban leírt `POST /v1/messages`-en
 * áll.
 */
beforeEach(function () {
    config()->set('ventpay.mail.driver', 'ventmail');
    config()->set('ventpay.family.ventmail_enabled', true);
    config()->set('ventpay.mail.ventmail.url', 'https://ventmail.test/v1');
    config()->set('ventpay.mail.ventmail.api_key', 'vm_test_secret_key');
    config()->set('ventpay.mail.ventmail.from', 'ventPay <noreply@ventureco.group>');
    config()->set('ventpay.mail.ventmail.max_attempts', 5);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);

    $this->message = new MailMessage(
        to: 'anna@example.test',
        subject: null,
        template: 'ventpay.dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-secret-0001', 'failure_code' => 'insufficient_funds'],
    );
});

it('a Mailer kontraktus mögött a VentMailMailer áll, ha a driver ventmail', function () {
    expect(app(Mailer::class))->toBeInstanceOf(VentMailMailer::class);
});

it('nem hív ventMailt azonnal — sort ír, és a jobot a saját sorára teszi, a tenanttal együtt', function () {
    Queue::fake();

    app(Mailer::class)->send($this->message);

    Queue::assertPushedOn(SendVentMailMessage::QUEUE, SendVentMailMessage::class);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('pending');

    Queue::assertPushed(
        SendVentMailMessage::class,
        fn (SendVentMailMessage $job): bool => $job->mailDispatchId === $row->id && $job->tenantId === $row->tenant_id
    );
});

it('pontosan a ventMail szerződésének megfelelő kérést küld — hitelesítés, mezők, Idempotency-Key', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'message' => 'Queued. Thank you.', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send($this->message);

    /** @var object{id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    Http::assertSent(function (Request $request) use ($row): bool {
        expect($request->url())->toBe('https://ventmail.test/v1/messages')
            ->and($request->method())->toBe('POST')
            ->and($request->header('Authorization'))->toBe(['Bearer vm_test_secret_key'])
            ->and($request->header('Idempotency-Key'))->toBe([$row->id])
            ->and($request->isJson())->toBeTrue()
            ->and($request['from'])->toBe('ventPay <noreply@ventureco.group>')
            ->and($request['to'])->toBe('anna@example.test')
            // The template owns the subject (ventMail v1.6.3): no override is sent.
            ->and($request->data())->not->toHaveKey('subject')
            ->and($request['template'])->toBe('ventpay.dunning.customer_action_required')
            ->and($request['v:billing_document_id'])->toBe('doc-secret-0001')
            ->and($request['v:failure_code'])->toBe('insufficient_funds');

        return true;
    });
});

it('S5: egy visszagurult hívói tranzakcióból SOSEM megy ki HTTP-hívás', function () {
    // A sor insertje a saját, beágyazott tranzakciójában van — az önmagában
    // is visszagurulna a hívóéval együtt. A dispatch()->afterCommit() a
    // második biztosíték: bármelyik szinten dől el, hogy a döntés sosem
    // történt meg, a vezetéken kimenő hívásnak sem szabad megtörténnie.
    Http::fake();

    try {
        DB::transaction(function (): void {
            app(Mailer::class)->send($this->message);

            throw new RuntimeException('a hívó visszagurul');
        });
    } catch (RuntimeException) {
    }

    Http::assertNothingSent();
    expect(DB::table('mail_dispatches')->count())->toBe(0);
});

it('sikeres válaszra elküldöttre állítja a sort', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send($this->message);

    /** @var object{status: string, sent_at: ?string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('sent')
        ->and($row->sent_at)->not->toBeNull();
});

it('küldés után a link-értékű változók (`*_url`) kikerülnek a sorból — a ventMail megkapta, a ventPay nem őrzi (M7.6, #176 (2))', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send(new MailMessage(
        to: 'anna@example.test',
        subject: null,
        template: 'ventpay.dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-1', 'failure_code' => 'card_unusable', 'card_update_url' => 'https://pay.example.test/p/card/example-link'],
    ));

    // v1.38.1 (ventMail review): a link-valued variable is not a `v:` field — ventMail keeps `t:` encrypted,
    // wipes it after the send and echoes it into no event, log API or webhook. v1.44.2: ventMail's intake reads
    // ONE `t:` field, `t:variables`, a JSON object (Mailgun's convention); a `t:<name>` field is dropped.
    Http::assertSent(function (Request $request): bool {
        $variables = json_decode((string) $request['t:variables'], true);

        return $variables === ['card_update_url' => 'https://pay.example.test/p/card/example-link']
            && ! array_key_exists('t:card_update_url', $request->data())
            && ! array_key_exists('v:card_update_url', $request->data())
            && $request['v:billing_document_id'] === 'doc-1'
            && $request['v:failure_code'] === 'card_unusable';
    });

    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('sent')
        ->and(json_decode((string) $row->data, true))->toEqualCanonicalizing(['billing_document_id' => 'doc-1', 'failure_code' => 'card_unusable'])
        ->and((string) $row->data)->not->toContain('example-link');
});

it('elutasított küldés után sem marad link a sorban', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'MISSING_RECIPIENT', 'message' => 'x']], 400)]);

    app(Mailer::class)->send(new MailMessage(
        to: 'anna@example.test',
        subject: null,
        template: 'ventpay.dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-1', 'card_update_url' => 'https://pay.example.test/p/card/example-link'],
    ));

    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('failed')
        ->and((string) $row->data)->not->toContain('example-link')
        ->and(json_decode((string) $row->data, true))->toBe(['billing_document_id' => 'doc-1']);
});

it('4xx elutasításra NEM próbálja újra — a sor elmarasztaltra áll, kivétel nem szökik ki', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'MISSING_RECIPIENT', 'message' => 'Legalább egy címzett kötelező.']], 400)]);

    app(Mailer::class)->send($this->message);

    /** @var object{status: string, last_error: ?string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('failed')
        ->and($row->last_error)->toContain('MISSING_RECIPIENT');
});

it('5xx válaszra ÚJRAPRÓBÁLHATÓ kivétel terjed tovább, a sor nem áll elmarasztaltra', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'INTERNAL']], 500)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(MailTemporarilyUnavailable::class);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('pending')
        ->and((int) $reread->attempts)->toBe(1);
});

it('időtúllépésre (kapcsolati hiba) is ÚJRAPRÓBÁLHATÓ kivétel terjed tovább', function () {
    Http::fake(function (): never {
        throw new ConnectionException('timed out');
    });

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(MailTemporarilyUnavailable::class);
});

it('a 4xx-et a job saját maga MailRefused kivétellel osztályozza, elkapva, nem terjesztve', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'VALIDATION_ERROR']], 422)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);

    // MailRefused-t belül kapja el — a handle() maga nem dob, a queue tehát
    // nem próbálja újra.
    expect(fn () => app()->call([$job, 'handle']))->not->toThrow(MailRefused::class);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();
    expect($reread->status)->toBe('failed');
});

it('401/403-ra konfigurációs hibaként terjed tovább a kivétel — a sor pending marad, Log::error szól', function (int $status) {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'UNAUTHENTICATED']], $status)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    Log::spy();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(MailMisconfigured::class);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    // Nem a kérés volt hibás — a hitelesítő adat. A sor pending marad, hogy
    // a queue saját retry/backoff-ja próbálja újra, amint a kulcs javítva
    // van, és nem íródik `failed`-nek, ami épp ezt tagadná le.
    expect($reread->status)->toBe('pending')
        ->and((int) $reread->attempts)->toBe(1);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(fn (string $message, array $context = []): bool => array_key_exists('mail_dispatch_id', $context)
            && array_key_exists('reason', $context));
})->with([401, 403]);

it('a job kilép, ha a sor státusza már nem pending — nem kérdezi meg ventMailt kétszer', function () {
    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    DB::table('mail_dispatches')->where('id', $row->id)->update(['status' => 'sent']);

    Http::fake();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);
    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

it('BLOCKER: a job kötetlen tenant-kontextusban (valódi worker esete) is végigfut és sikeresre állítja a sort', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    // A valódi worker esete: a jobot feldolgozó process-ben SEMMI nincs
    // kötve, amíg a job maga nem köti — ez az, ami a review előtt hiányzott,
    // és ami miatt a sor örökre pending maradt volna, PII-vel.
    app(TenantContext::class)->forget();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);
    app()->call([$job, 'handle']);

    // Az assertekhez vissza kell kötni — a job a saját futása végén a
    // korábbi (üres) kötést állítja vissza, ahogy `runFor()`-nak kell.
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('sent')
        ->and($reread->sent_at)->not->toBeNull();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ventmail.test/v1/messages');
});

it('BLOCKER: a failed() is kötetlen tenant-kontextusban is elmarasztaltra tudja állítani a sort — MailRefused-nál', function () {
    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    app(TenantContext::class)->forget();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);
    $job->failed(MailRefused::withCode('VALIDATION_ERROR'));

    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('failed')
        ->and($reread->last_error)->not->toBeNull();
});

it('SHOULD (replayability): MailMisconfigured-nél a tries kimerülése UTÁN is pending marad a sor, csak a last_error íródik', function () {
    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);
    // A queue ezt hívja, miután minden retry elfogyott.
    $job->failed(MailMisconfigured::withCode('UNAUTHENTICATED'));

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('pending')
        ->and($reread->last_error)->toContain('UNAUTHENTICATED');
});

it('SHOULD (replayability): MailTemporarilyUnavailable-nél a tries kimerülése UTÁN is pending marad a sor', function () {
    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);
    $job->failed(MailTemporarilyUnavailable::because('connection timed out'));

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('pending')
        ->and($reread->last_error)->not->toBeNull();
});

it('SHOULD (replayability): 401 → tries kimerül → a kulcs javítása után az újrafuttatott job elküldi, a sor sent lesz', function () {
    // Egy sorozat: az első hívás a rossz kulccsal bukik (ezt ismételné a
    // queue backoff-fal, amíg a tries el nem fogy), a második — a kulcs
    // javítása utáni újrafuttatás — sikerrel jár.
    Http::fake(['ventmail.test/*' => Http::sequence()
        ->push(['error' => ['code' => 'UNAUTHENTICATED']], 401)
        ->push(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string, tenant_id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id, $row->tenant_id, Mode::Live);

    // Egy valódi próbálkozás a rossz kulccsal.
    expect(fn () => app()->call([$job, 'handle']))->toThrow(MailMisconfigured::class);

    // A tries kimerül — a queue ekkor hívja meg a failed()-et.
    $job->failed(MailMisconfigured::withCode('UNAUTHENTICATED'));

    expect(DB::table('mail_dispatches')->where('id', $row->id)->value('status'))->toBe('pending');

    // A kulcs javítva — ventMail most már elfogadja. Ugyanez a job (vagy
    // egy kézi queue:retry/horizon:retry) újrafuttatva talál mit tenni,
    // mert a sor pending maradt.
    app()->call([$job, 'handle']);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();

    expect($reread->status)->toBe('sent')
        ->and($reread->sent_at)->not->toBeNull();
});

it('a naplóban EGYETLEN híváson sem jelenik meg sem a címzett, sem a sablon-adat', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'MISSING_RECIPIENT']], 400)]);

    /** @var list<MessageLogged> $logged */
    $logged = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event;
    });

    app(Mailer::class)->send($this->message);

    expect($logged)->not->toBeEmpty();

    foreach ($logged as $entry) {
        $flat = $entry->message.json_encode($entry->context, JSON_THROW_ON_ERROR);

        expect($flat)->not->toContain('anna@example.test')
            ->and($flat)->not->toContain('doc-secret-0001');
    }
});

it('nem küld — és nem is ír a mail_dispatches táblába — ha a driver null marad', function () {
    config()->set('ventpay.mail.driver', 'null');
    app()->forgetInstance(Mailer::class);

    Http::fake();

    app(Mailer::class)->send($this->message);

    Http::assertNothingSent();
    expect(DB::table('mail_dispatches')->count())->toBe(0);
});

it('ugyanazzal a hívói idempotencia-kulccsal nem ír második sort', function () {
    Queue::fake();

    $again = new MailMessage(
        to: $this->message->to,
        subject: $this->message->subject,
        template: $this->message->template,
        data: $this->message->data,
        idempotencyKey: 'dunning-process-'.Str::uuid(),
    );

    app(Mailer::class)->send($again);
    app(Mailer::class)->send($again);

    expect(DB::table('mail_dispatches')->count())->toBe(1);
    Queue::assertPushed(SendVentMailMessage::class, 1);
});

it('a teszt világ soha nem küld levelet — bekapcsolt ventMail mellett sem, csak naplóz (ADR 0004)', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Log::spy();

    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(Mailer::class)->send($this->message), Mode::Test);

    Queue::assertNothingPushed();
    expect(app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('mail_dispatches')->count(), Mode::Test))->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(fn (string $message): bool => str_contains($message, 'test world does not send'))->once();
});

it('a teszt világ sorba állt levelét a küldő job sem küldi el — elfojtja, újrapróbálás nélkül (U2c review)', function () {
    // A row queued in the test world before the mailer refused to: copied
    // from a live one into the test world, as an old release would have left it.
    Queue::fake();
    Http::preventStrayRequests();
    app(Mailer::class)->send($this->message);
    $live = (array) DB::table('mail_dispatches')->first();
    $id = (string) Str::uuid();

    app(TenantContext::class)->runFor($this->tenant->id, function () use ($live, $id): void {
        unset($live['livemode']);
        DB::table('mail_dispatches')->insert(['id' => $id, 'idempotency_key' => null] + $live);
    }, Mode::Test);

    app()->call([new SendVentMailMessage($id, $this->tenant->id, Mode::Test), 'handle']);

    $status = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('mail_dispatches')->where('id', $id)->value('status'), Mode::Test);
    expect($status)->toBe('suppressed');
    Http::assertNothingSent();
});

it('a sablon tárgyát a sor üresen tárolja, és a küldő job nem tesz `subject` mezőt a kérésre', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send($this->message);

    expect(DB::table('mail_dispatches')->value('subject'))->toBe('');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('subject', $request->data()));
});

it('egy kimondott tárgyat (régi sor, más hívó) továbbra is elküld — a kérés tárgya nyer', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send(new MailMessage(
        to: 'anna@example.test',
        subject: 'Explicit subject',
        template: 'ventpay.dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-1'],
    ));

    Http::assertSent(fn (Request $request): bool => $request['subject'] === 'Explicit subject');
});

it('a dunning értesítés pontosan a ventMail sablon három változóját küldi, tárgy nélkül (M7.6: a kártyafrissítő link a törzsben)', function () {
    $message = DunningCustomerNotice::message('anna@example.test', 'doc-1', 'card_declined', 'k', 'customer:1');

    expect($message->template)->toBe('ventpay.dunning.customer_action_required')
        ->and($message->subject)->toBeNull()
        ->and($message->data)->toBe(['billing_document_id' => 'doc-1', 'failure_code' => 'card_declined', 'card_update_url' => null]);

    $linked = DunningCustomerNotice::message('anna@example.test', 'doc-1', 'card_unusable', 'k', 'customer:1', 'https://pay.example.test/p/card/example-link');

    expect($linked->subject)->toBeNull()
        ->and($linked->data['card_update_url'])->toBe('https://pay.example.test/p/card/example-link');
});

it('t:variables is a JSON object of string values: several links, booleans cast, slashes and unicode unescaped', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send(new MailMessage(
        to: 'anna@example.test',
        subject: null,
        template: 'ventpay.test',
        data: ['a_url' => 'https://pay.example.test/p/x/é', 'b_url' => 'https://pay.example.test/p/y', 'flag' => true],
    ));

    Http::assertSent(function (Request $request): bool {
        $raw = (string) $request['t:variables'];

        return $raw === '{"a_url":"https://pay.example.test/p/x/é","b_url":"https://pay.example.test/p/y"}'
            && $request['v:flag'] === 'true';
    });
});

it('no link variable, no t:variables field', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send($this->message);

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('t:variables', $request->data())
        && $request['v:failure_code'] === 'insufficient_funds');
});

it('the document_ready notice carries document_url inside t:variables', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send(DocumentCustomerNotice::message(
        'anna@example.test', 'doc-1', 'VEM-2026-1', 'https://pay.example.test/p/invoice/example-link', 'k-doc-1', 'customer:1',
    ));

    Http::assertSent(function (Request $request): bool {
        $variables = json_decode((string) $request['t:variables'], true);

        return $request['template'] === 'ventpay.invoice.document_ready'
            && $variables === ['document_url' => 'https://pay.example.test/p/invoice/example-link']
            && ! array_key_exists('t:document_url', $request->data())
            && $request['v:document_number'] === 'VEM-2026-1';
    });
});

it('a link never appears in a v: field nor in any log line', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'MISSING_RECIPIENT']], 400)]);

    /** @var list<MessageLogged> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event;
    });

    app(Mailer::class)->send(new MailMessage(
        to: 'anna@example.test',
        subject: null,
        template: 'ventpay.dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-1', 'card_update_url' => 'https://pay.example.test/p/card/example-link'],
    ));

    Http::assertSent(function (Request $request): bool {
        foreach ($request->data() as $name => $value) {
            if (str_starts_with((string) $name, 'v:') && str_contains((string) $value, 'example-link')) {
                return false;
            }
        }

        return true;
    });

    expect($logged)->not->toBeEmpty();

    foreach ($logged as $entry) {
        expect($entry->message.json_encode($entry->context, JSON_THROW_ON_ERROR))->not->toContain('example-link');
    }
});
