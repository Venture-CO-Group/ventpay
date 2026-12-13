<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Mail\SendVentMailMessage;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * The single caller `ventpay-fejlesztesi-terv.md` M6 names for ventMail's
 * activation: `DatabaseDunningProcesses::askCustomer()` already calls
 * `Mailer::send()` from inside `afterCommit()` (specifikáció 15). This proves
 * the live driver reaches that path with no change to Dunning itself — the
 * whole point of `Mailer` being a Platform Domain contract.
 */
beforeEach(function () {
    config()->set('ventpay.mail.driver', 'ventmail');
    config()->set('ventpay.family.ventmail_enabled', true);
    config()->set('ventpay.mail.ventmail.url', 'https://ventmail.test/v1');
    config()->set('ventpay.mail.ventmail.api_key', 'vm_test_secret_key');
    config()->set('ventpay.mail.ventmail.from', 'ventPay <noreply@ventureco.group>');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Live);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
    // The real recipient comes from Customers::billingEmail() — the fixture
    // customer needs one on file for askCustomer() to queue anything at all.
    DB::table('customers')->where('id', $this->customerId)->update(['email' => 'anna@example.test']);
});

it('az ügyfélre váró dunning-folyamat a commit UTÁN sorba állítja a ventMail küldést', function () {
    Queue::fake();

    /** @var object{customer_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $this->documentId)->first();

    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => 'authentication_required',
    ], (string) Str::uuid(), $this->tenant->id));

    // askCustomer() íratja a döntést, majd a mailer->send()-et afterCommit()
    // mögé teszi — mire ide érünk, a tranzakció már lezárult, tehát a sornak
    // és a jobnak is léteznie kell.
    Queue::assertPushedOn(SendVentMailMessage::QUEUE, SendVentMailMessage::class);

    /** @var object{template: string, to: string, subject_ref: ?string, idempotency_key: ?string} $row */
    $row = DB::table('mail_dispatches')->first();

    /** @var object{id: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($row)->not->toBeNull()
        ->and($row->template)->toBe('ventpay.dunning.customer_action_required')
        ->and($row->to)->toBe('anna@example.test')
        // S1: opaque, so an erasure request can find the row after the
        // address on file has moved on.
        ->and($row->subject_ref)->toBe('customer:'.$this->customerId)
        // S4(b): one ask, one row. Namespaced per path ('failed' here) —
        // NIT (PR #93): a 'skipped' ask and a 'failed' ask can land on the
        // same numeric attempt, and un-namespaced they collided.
        ->and($row->idempotency_key)->toBe('dunning:'.$process->id.':failed:0');
});

it('ugyanannak a payment.failed eseménynek a megismétlése nem ír második mail_dispatches sort', function () {
    Queue::fake();

    /** @var object{customer_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $this->documentId)->first();

    $event = new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => 'authentication_required',
    ], (string) Str::uuid(), $this->tenant->id);

    // A re-run sweep or a redelivered relay event reaching the SAME already
    // awaiting_customer process — the exact case the idempotency key exists
    // for.
    Event::dispatch($event);
    Event::dispatch($event);

    expect(DB::table('mail_dispatches')->count())->toBe(1);
});

it('a sor a valódi ventMail-hívás után elküldöttre áll — végponttól végpontig', function () {
    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    /** @var object{customer_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $this->documentId)->first();

    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => 'authentication_required',
    ], (string) Str::uuid(), $this->tenant->id));

    /** @var object{status: string} $row */
    $row = DB::table('mail_dispatches')->first();

    expect($row->status)->toBe('sent');

    /** @var object{state: string} $process */
    $process = DB::table('dunning_processes')->first();

    // The mail's own fate never rewrites the dunning decision it was raised
    // from — that stays what askCustomer() set, whatever ventMail answers.
    expect($process->state)->toBe('awaiting_customer');
});

it('e-mail nélküli ügyfélre nem ír mail_dispatches sort és nem hív ventMailt', function () {
    DB::table('customers')->where('id', $this->customerId)->update(['email' => null]);

    Http::fake();

    /** @var object{customer_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $this->documentId)->first();

    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => 'authentication_required',
    ], (string) Str::uuid(), $this->tenant->id));

    Http::assertNothingSent();
    expect(DB::table('mail_dispatches')->count())->toBe(0);
});

it('a tenant által kikapcsolt értesítésnél a döntés megmarad, de nem készül mail_dispatches sor (U10)', function () {
    Queue::fake();
    app(CurrentActor::class)->bind(AuditActor::member('sso-owner'), ['owner']);
    app(NotificationSettings::class)->set('dunning.customer_action_required', false);

    /** @var object{customer_id: string} $document */
    $document = DB::table('billing_documents')->where('id', $this->documentId)->first();

    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'customer_id' => (string) $document->customer_id,
        'payment_state' => 'failed',
        'failure_code' => 'authentication_required',
    ], (string) Str::uuid(), $this->tenant->id));

    expect(DB::table('mail_dispatches')->count())->toBe(0)
        ->and(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');
    Queue::assertNothingPushed();
});
