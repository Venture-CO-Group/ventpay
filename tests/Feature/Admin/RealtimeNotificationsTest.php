<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\Realtime\NotificationBroadcast;
use App\Modules\Admin\Application\Realtime\RealtimeSettings;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.2: Reverb realtime for the notification centre.
 *
 * The channel is private, one per tenant and per world; the subscription is
 * authorised from the ventSSO admin session and nothing else; the broadcast
 * carries an id, a kind and a time. Without Reverb the bell polls, as before.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'rt-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'rt-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    // Obviously fake, and never contacted: signing a channel is arithmetic.
    $this->reverb = fn () => config()->set([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-app-key',
        'broadcasting.connections.reverb.secret' => 'test-app-secret-0123456789-abcdefghij',
        'broadcasting.connections.reverb.app_id' => '100001',
    ]);

    $this->session = fn (string $role = 'readonly', ?string $mode = null): array => array_filter([
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => $mode,
    ], fn ($v) => $v !== null);

    $this->subscribe = fn (string $channel, array $session, string $socket = '1234.5678') => $this
        ->withSession($session)
        ->postJson('/admin/broadcasting/auth', ['socket_id' => $socket, 'channel_name' => $channel]);

    $this->alarm = fn (string $name = 'payment.outcome_unknown', array $payload = []) => app(Outbox::class)
        ->record(new OutboxEvent($name, $payload + ['payment_id' => (string) Str::uuid()]));
});

it('authorises the own tenant and world with a signature over socket and channel', function () {
    ($this->reverb)();
    $channel = "private-ventpay.admin.{$this->tenant->id}.test";

    $response = ($this->subscribe)($channel, ($this->session)())->assertOk();

    expect($response->json())->toBe([
        'auth' => 'test-app-key:'.hash_hmac('sha256', "1234.5678:{$channel}", 'test-app-secret-0123456789-abcdefghij'),
    ]);
});

it('follows the session world: live session, live channel', function () {
    ($this->reverb)();

    ($this->subscribe)("private-ventpay.admin.{$this->tenant->id}.live", ($this->session)('readonly', 'live'))->assertOk();
    ($this->subscribe)("private-ventpay.admin.{$this->tenant->id}.test", ($this->session)('readonly', 'live'))->assertForbidden();
});

it('refuses the other world of the same tenant', function () {
    ($this->reverb)();

    ($this->subscribe)("private-ventpay.admin.{$this->tenant->id}.live", ($this->session)('readonly', 'test'))->assertForbidden();
});

it('refuses a foreign tenant even though the signed-in person may select it', function () {
    ($this->reverb)();

    ($this->subscribe)("private-ventpay.admin.{$this->other->id}.test", ($this->session)())->assertForbidden();
});

it('refuses a person with no session, and one with no admin role', function () {
    ($this->reverb)();
    $channel = "private-ventpay.admin.{$this->tenant->id}.test";

    // The admin session middleware's own answer to a signed-out write.
    ($this->subscribe)($channel, [])->assertUnauthorized();
    ($this->subscribe)($channel, ($this->session)('guest'))->assertForbidden();
});

it('refuses channels that are not ours: public, presence, malformed', function (string $channel) {
    ($this->reverb)();

    ($this->subscribe)(str_replace('{t}', $this->tenant->id, $channel), ($this->session)())->assertForbidden();
})->with([
    'public' => ['ventpay.admin.{t}.test'],
    'presence' => ['presence-ventpay.admin.{t}.test'],
    'other family' => ['private-ventpay.customer.{t}.test'],
    'wildcard' => ['private-ventpay.admin.*.test'],
    'junk' => ['private-'],
]);

it('answers 404 when realtime is off, and 422 for a malformed socket id', function () {
    $channel = "private-ventpay.admin.{$this->tenant->id}.test";

    // The default: the null driver.
    ($this->subscribe)($channel, ($this->session)())->assertNotFound();

    ($this->reverb)();
    ($this->subscribe)($channel, ($this->session)(), 'not-a-socket')->assertUnprocessable();
});

it('broadcasts a raised alarm to its own tenant and world only', function () {
    ($this->reverb)();
    Event::fake([NotificationBroadcast::class]);

    ($this->alarm)();
    app(TenantContext::class)->runFor($this->tenant->id, fn () => ($this->alarm)('payment.money_after_close'), Mode::Live);
    app(TenantContext::class)->runFor($this->other->id, fn () => ($this->alarm)('payment.refund_contradicted'), Mode::Test);

    $channels = [];
    Event::assertDispatched(NotificationBroadcast::class, function (NotificationBroadcast $event) use (&$channels): bool {
        $channels[$event->kind] = array_map(fn (PrivateChannel $c): string => $c->name, $event->broadcastOn());

        return true;
    });

    expect($channels)->toBe([
        'payment.outcome_unknown' => ["private-ventpay.admin.{$this->tenant->id}.test"],
        'payment.money_after_close' => ["private-ventpay.admin.{$this->tenant->id}.live"],
        'payment.refund_contradicted' => ["private-ventpay.admin.{$this->other->id}.test"],
    ]);
});

it('broadcasts once per source event and never for an ordinary event', function () {
    ($this->reverb)();
    Event::fake([NotificationBroadcast::class]);

    $event = new OutboxEvent('payment.outcome_unknown', ['payment_id' => 'x']);
    app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x');
    app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x');
    ($this->alarm)('payment.succeeded');

    Event::assertDispatchedTimes(NotificationBroadcast::class, 1);
});

it('waits for the commit of the change it announces, and then announces once', function () {
    ($this->reverb)();
    Event::fake([NotificationBroadcast::class]);

    DB::transaction(function () {
        ($this->alarm)();

        // Written, not yet announced: a rollback would otherwise announce what never happened.
        expect(DB::table('admin_notifications')->count())->toBe(1);
        Event::assertNotDispatched(NotificationBroadcast::class);
    });

    Event::assertDispatchedTimes(NotificationBroadcast::class, 1);
});

it('announces nothing for a change that rolls back', function () {
    ($this->reverb)();
    Event::fake([NotificationBroadcast::class]);

    try {
        DB::transaction(function () {
            ($this->alarm)();

            throw new RuntimeException('the state change failed');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('admin_notifications')->count())->toBe(0);
    Event::assertNotDispatched(NotificationBroadcast::class);
});

it('survives a queue that is down at the moment of commit: the caller transaction does not throw and the alarm stays', function () {
    ($this->reverb)();

    // The REAL broadcast manager: `broadcast()` goes through its `event()` and
    // `queue()`; only the queue connection behind it is dead, as Redis is.
    $pushes = new ArrayObject;
    Queue::extend('dead-redis', fn () => new class($pushes) implements ConnectorInterface
    {
        public function __construct(private ArrayObject $pushes) {}

        public function connect(array $config): QueueContract
        {
            return new class($this->pushes) extends SyncQueue
            {
                public function __construct(private ArrayObject $pushes) {}

                public function push($job, $data = '', $queue = null)
                {
                    $this->pushes[] = $queue;

                    throw new RuntimeException('redis is down');
                }
            };
        }
    });
    config()->set(['queue.default' => 'dead-redis', 'queue.connections.dead-redis' => ['driver' => 'dead-redis']]);
    $log = Log::spy();
    $afterwards = [];

    // The outer transaction is the caller's (the state change the alarm describes).
    $result = DB::transaction(function () use (&$afterwards) {
        ($this->alarm)();
        DB::afterCommit(function () use (&$afterwards) {
            $afterwards[] = 'a later callback still ran';
        });

        return 'committed';
    });

    // The failing path really ran: the push was attempted, once, after the commit.
    expect($pushes->getArrayCopy())->toBe(['default'])
        ->and($result)->toBe('committed')
        ->and($afterwards)->toBe(['a later callback still ran'])
        ->and(DB::table('admin_notifications')->count())->toBe(1);

    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'announced in realtime')
        && $context['exception'] === RuntimeException::class)->once();
});

it('carries an id, a kind and a time, and nothing from the event payload', function () {
    ($this->reverb)();
    Event::fake([NotificationBroadcast::class]);

    ($this->alarm)('payment.outcome_unknown', [
        'card' => 'card-leak-7731',
        'email' => 'anna@example.com',
        'client_secret' => 'cs-leak-9f3a',
        'amount_minor' => 12345,
        'iban' => 'HU42117730161111101800000000',
    ]);

    $payload = null;
    Event::assertDispatched(NotificationBroadcast::class, function (NotificationBroadcast $event) use (&$payload): bool {
        $payload = $event->broadcastWith();

        return true;
    });

    expect(array_keys($payload))->toBe(['id', 'kind', 'at'])
        ->and($payload['id'])->toBe(DB::table('admin_notifications')->value('id'))
        ->and($payload['kind'])->toBe('payment.outcome_unknown');

    // Without the id: a random uuid may spell any digits the needles look for.
    $json = json_encode(Arr::except($payload, ['id']), JSON_THROW_ON_ERROR);
    foreach (['card-leak', 'anna@', 'cs-leak', '12345', 'HU42'] as $needle) {
        expect($json)->not->toContain($needle);
    }
});

it('names the event for the client and keeps the queue light', function () {
    $event = new NotificationBroadcast((string) Str::uuid(), (string) Str::uuid(), Mode::Live, 'fx.rate_stale', now()->toIso8601String());

    // It travels through the queue as a job payload.
    $revived = unserialize(serialize($event));

    expect($event->broadcastAs())->toBe('notification.raised')
        ->and($event->broadcastQueue())->toBe('default')
        ->and($revived->broadcastWith())->toBe($event->broadcastWith())
        ->and($revived->broadcastOn()[0]->name)->toBe($event->broadcastOn()[0]->name);
});

it('never lets a broadcast failure undo the alarm', function () {
    ($this->reverb)();
    Event::listen(NotificationBroadcast::class, fn () => throw new RuntimeException('reverb is down'));

    ($this->alarm)();

    expect(DB::table('admin_notifications')->count())->toBe(1);
});

it('queues nothing at all while Reverb is off', function () {
    Queue::fake();

    ($this->alarm)();

    Queue::assertNothingPushed();
    expect(DB::table('admin_notifications')->count())->toBe(1);
});

it('degrades to polling: with Reverb off the bell still lists, and the shell offers no socket', function () {
    $log = Log::spy();

    expect(config('broadcasting.default'))->toBe('null');

    ($this->alarm)();

    // The null connection is a connection, not a swallowed "no such connection".
    $log->shouldNotHaveReceived('warning', [Mockery::pattern('/realtime/'), Mockery::any()]);

    $this->withSession(($this->session)())->getJson('/admin/notifications')
        ->assertOk()->assertJsonPath('unread', 1);

    $this->withSession(($this->session)())->get('/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.realtime', null));
});

it('tells the shell where to connect, with the channel of this session and no secret', function () {
    ($this->reverb)();
    // From configuration, never from the request's Host header.
    config()->set('app.url', 'https://pay.example.test');

    $response = $this->withSession(($this->session)('readonly', 'live'))->get('/admin');

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('shell.realtime.key', 'test-app-key')
        ->where('shell.realtime.channel', "private-ventpay.admin.{$this->tenant->id}.live")
        ->where('shell.realtime.authEndpoint', '/admin/broadcasting/auth')
        ->where('shell.realtime.url', 'wss://pay.example.test/app')
        ->missing('shell.realtime.secret'));

    expect($response->getContent())->not->toContain('test-app-secret-0123456789-abcdefghij');
});

it('builds the socket address from configuration, not from the Host header', function () {
    ($this->reverb)();
    config()->set('app.url', 'https://pay.example.test');

    $this->withSession(($this->session)())->get('http://evil.example/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.realtime.url', 'wss://pay.example.test/app'));

    config()->set('ventpay.realtime.public_url', 'ws://127.0.0.1:8093/app/');
    $this->withSession(($this->session)())->get('/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.realtime.url', 'ws://127.0.0.1:8093/app'));

    // Neither configured: no guess from the request, so no socket (the bell polls).
    config()->set('ventpay.realtime.public_url', '');
    config()->set('app.url', '');
    $this->withSession(($this->session)())->get('/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.realtime', null));
});

it('offers no socket while Reverb has no key', function () {
    ($this->reverb)();
    config()->set('broadcasting.connections.reverb.key', '');

    $this->withSession(($this->session)())->get('/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.realtime', null));
});

it('offers no socket while the Reverb secret is shorter than 32 characters', function (string $secret, bool $on) {
    ($this->reverb)();
    config()->set('broadcasting.connections.reverb.secret', $secret);

    expect(app(RealtimeSettings::class)->enabled())->toBe($on);

    // A short secret never reaches the broadcast side either: no job for nobody.
    Queue::fake();
    ($this->alarm)();
    $on ? Queue::assertPushed(BroadcastEvent::class) : Queue::assertNothingPushed();

    $this->withSession(($this->session)())->get('/admin')
        ->assertInertia(fn (AssertableInertia $page) => $on
            ? $page->where('shell.realtime.key', 'test-app-key')
            : $page->where('shell.realtime', null));
})->with([
    'empty' => ['', false],
    'one short' => [str_repeat('s', 31), false],
    'blanks around a short one' => ['  '.str_repeat('s', 20).'  ', false],
    'exactly 32' => [str_repeat('s', 32), true],
    'what set-secret.sh asks for' => [bin2hex(random_bytes(32)), true],
]);
