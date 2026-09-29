<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Mail\SendVentMailMessage;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Domain\Mail\MailTemporarilyUnavailable;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Mail\VentMailMailer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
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
    app(TenantContext::class)->bind($this->tenant->id);

    $this->message = new MailMessage(
        to: 'anna@example.test',
        subject: 'Action needed on your payment',
        template: 'dunning.customer_action_required',
        data: ['billing_document_id' => 'doc-secret-0001', 'failure_code' => 'insufficient_funds'],
    );
});

it('a Mailer kontraktus mögött a VentMailMailer áll, ha a driver ventmail', function () {
    expect(app(Mailer::class))->toBeInstanceOf(VentMailMailer::class);
});

it('nem hív ventMailt azonnal — sort ír, és a jobot a saját sorára teszi', function () {
    Queue::fake();

    app(Mailer::class)->send($this->message);

    Queue::assertPushedOn(SendVentMailMessage::QUEUE, SendVentMailMessage::class);

    /** @var object{id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('pending');

    Queue::assertPushed(
        SendVentMailMessage::class,
        fn (SendVentMailMessage $job): bool => $job->mailDispatchId === $row->id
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
            ->and($request['subject'])->toBe('Action needed on your payment')
            ->and($request['template'])->toBe('dunning.customer_action_required')
            ->and($request['v:billing_document_id'])->toBe('doc-secret-0001')
            ->and($request['v:failure_code'])->toBe('insufficient_funds');

        return true;
    });
});

it('sikeres válaszra elküldöttre állítja a sort', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(Mailer::class)->send($this->message);

    /** @var object{status: string, sent_at: ?string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('sent')
        ->and($row->sent_at)->not->toBeNull();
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

    $job = new SendVentMailMessage($row->id);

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

    /** @var object{id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(MailTemporarilyUnavailable::class);
});

it('a 4xx-et a job saját maga MailRefused kivétellel osztályozza, elkapva, nem terjesztve', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'VALIDATION_ERROR']], 422)]);

    Queue::fake();
    app(Mailer::class)->send($this->message);

    /** @var object{id: string} $row */
    $row = DB::table('mail_dispatches')->first();

    $job = new SendVentMailMessage($row->id);

    // MailRefused-t belül kapja el — a handle() maga nem dob, a queue tehát
    // nem próbálja újra.
    expect(fn () => app()->call([$job, 'handle']))->not->toThrow(MailRefused::class);

    $reread = DB::table('mail_dispatches')->where('id', $row->id)->first();
    expect($reread->status)->toBe('failed');
});

it('a naplóban sem a címzett, sem a sablon-adat nem jelenik meg', function () {
    Http::fake(['ventmail.test/*' => Http::response(['error' => ['code' => 'MISSING_RECIPIENT']], 400)]);

    Log::spy();

    app(Mailer::class)->send($this->message);

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context = []): bool {
            $flat = $message.json_encode($context, JSON_THROW_ON_ERROR);

            return ! str_contains($flat, 'anna@example.test')
                && ! str_contains($flat, 'doc-secret-0001');
        });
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
