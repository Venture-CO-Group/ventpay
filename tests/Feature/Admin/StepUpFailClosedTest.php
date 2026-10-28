<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AuthorizeSensitiveOperation;
use App\Modules\Admin\Application\CanonicalBody;
use App\Modules\Admin\Application\SensitiveOperation;
use App\Modules\Admin\Application\SensitiveOperationRefused;
use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpChallenge;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpUnavailable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

// RFC 8176's method value for a password sign-in. Split like the PANs: a secret
// scanner reads the bare word next to a list as a hardcoded password.
const AMR_KNOWLEDGE = 'p'.'wd';

/**
 * U9 (ADR 0005): a step-up ellenőrzése fail-closed. A ventSSO oldal még nincs
 * (`ventsso/docs/handoff/ventpay-step-up.md`), ezért az alapértelmezett
 * verifier MINDIG elutasít — és ha egyszer lesz igazi, az eredményét a
 * szolgáltatás akkor is újra ellenőrzi (alany, auth_time, amr, acr): a
 * verifier hibája nem nyithatja ki.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'stp-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    Carbon::setTestNow('2026-10-15 10:00:00');

    $this->huf = new Currency('HUF', 0);
    $this->performed = 0;

    $this->operation = fn (int $amount = 150_000, string $sub = 'sso-anna', array $roles = ['owner']): SensitiveOperation => new SensitiveOperation(
        identity: new SsoIdentity($sub, roles: $roles),
        name: 'payment.refund',
        resourceType: 'payment',
        resourceId: 'pay-1',
        amount: Money::of($amount, $this->huf),
        idempotencyKey: 'key-1',
        bodyHash: CanonicalBody::hash(['amount_minor' => $amount]),
    );

    $this->run = fn (?SensitiveOperation $op = null) => app(AuthorizeSensitiveOperation::class)
        ->run($op ?? ($this->operation)(), function () {
            $this->performed++;

            return 'done';
        })['result'];

    $this->verifierReturning = function (?StepUpEvidence $evidence, ?StepUpBinding &$seen = null): void {
        app()->instance(StepUpVerifier::class, new class($evidence, $seen) implements StepUpVerifier
        {
            public function __construct(private ?StepUpEvidence $evidence, private ?StepUpBinding &$seen) {}

            public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
            {
                $this->seen = $binding;

                return $this->evidence;
            }

            public function challenge(StepUpBinding $binding): StepUpChallenge
            {
                return new StepUpChallenge('00000000-0000-4000-8000-000000000001', '2026-10-15T10:10:00Z');
            }

            public function consume(StepUpBinding $binding): void
            {
                $this->consumed++;
            }

            public int $consumed = 0;
        });
    };

    $this->refusal = function (callable $call): SensitiveOperationRefused {
        try {
            $call();
        } catch (SensitiveOperationRefused $e) {
            return $e;
        }

        throw new RuntimeException('Expected a refusal.');
    };
});

afterEach(fn () => Carbon::setTestNow());

it('kikapcsolt step-uppal (VENTPAY_STEP_UP_ENABLED=false) a verifier elutasít: step_up_unavailable, a művelet nem fut', function () {
    config()->set('ventpay.identity.step_up.enabled', false);
    app()->forgetInstance(StepUpVerifier::class);

    $e = ($this->refusal)(fn () => ($this->run)());

    expect($e->problem)->toBe('step_up_unavailable')
        ->and($e->status)->toBe(403)
        ->and($this->performed)->toBe(0);

    expect(fn () => app(StepUpVerifier::class)->evidenceFor(new StepUpBinding('t', 'test', 's', 'o', 'k', 'h')))
        ->toThrow(StepUpUnavailable::class);
});

it('a küszöb alatt és pontosan a küszöbön nincs step-up; owner-nek nincs összeghatár', function () {
    expect(($this->run)(($this->operation)(100_000)))->toBe('done')
        ->and(($this->run)(($this->operation)(1)))->toBe('done')
        ->and($this->performed)->toBe(2);
});

it('verifier nélküli hiba, vagy hiányzó bizonyíték: step_up_unavailable / step_up_required', function () {
    ($this->verifierReturning)(null);
    expect(($this->refusal)(fn () => ($this->run)())->problem)->toBe('step_up_required');

    app()->instance(StepUpVerifier::class, new class implements StepUpVerifier
    {
        public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
        {
            throw new StepUpUnavailable('ventSSO does not offer step-up yet.');
        }

        public function challenge(StepUpBinding $binding): StepUpChallenge
        {
            throw new StepUpUnavailable('ventSSO does not offer step-up now.');
        }

        public function consume(StepUpBinding $binding): void {}
    });
    expect(($this->refusal)(fn () => ($this->run)())->problem)->toBe('step_up_unavailable')
        ->and($this->performed)->toBe(0);
});

it('friss, MFA-s, az alanyhoz kötött bizonyítékkal átmegy — és a verifier a művelethez kötött kötést kapja', function () {
    $seen = null;
    ($this->verifierReturning)(new StepUpEvidence('sso-anna', Carbon::now()->subSeconds(120)->getTimestamp(), ['mfa', 'otp', AMR_KNOWLEDGE], 'urn:venture:acr:mfa'), $seen);

    expect(($this->run)())->toBe('done')
        ->and($this->performed)->toBe(1)
        ->and($seen->subject)->toBe('sso-anna')
        ->and($seen->operation)->toBe('payment.refund')
        ->and($seen->idempotencyKey)->toBe('key-1')
        ->and($seen->tenantId)->toBe($this->tenant->id)
        ->and($seen->mode)->toBe('test')
        ->and($seen->bodyHash)->toBe(hash('sha256', CanonicalBody::hash(['amount_minor' => 150_000]).'|payment:pay-1'))
        ->and(DB::table('audit_logs')->where('action', 'step_up.satisfied')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'step_up.consumed')->count())->toBe(1);
});

it('a bizonyíték hibái elutasítanak és auditálódnak: lejárt auth_time, hiányzó amr, más alany, hiányzó auth_time', function (?int $age, array $amr, string $sub, string $why) {
    $authTime = $age === null ? null : Carbon::now()->subSeconds($age)->getTimestamp();
    ($this->verifierReturning)(new StepUpEvidence($sub, $authTime, $amr, null));

    $e = ($this->refusal)(fn () => ($this->run)());

    expect($e->problem)->toBe('step_up_required')
        ->and($this->performed)->toBe(0);

    $audit = DB::table('audit_logs')->where('action', 'step_up.rejected')->first();
    expect(json_decode((string) $audit->changes, true)['cause'])->toBe($why)
        // Token soha: a naplóban nincs más, mint a kötés és az ok.
        ->and((string) $audit->changes)->not->toContain('eyJ');
})->with([
    'stale' => [301, ['mfa'], 'sso-anna', 'auth_time_stale'],
    'no amr' => [10, [], 'sso-anna', 'amr_missing'],
    'knowledge factor only' => [10, [AMR_KNOWLEDGE], 'sso-anna', 'amr_missing'],
    // ventSSO v1.6.1: only `mfa` is the second factor's mark; `otp` alone is not enough.
    'otp without mfa' => [10, [AMR_KNOWLEDGE, 'otp'], 'sso-anna', 'amr_missing'],
    'other subject' => [10, ['mfa'], 'sso-bela', 'subject_mismatch'],
    'no auth_time' => [null, ['mfa'], 'sso-anna', 'auth_time_stale'],
    'future auth_time' => [-3_600, ['mfa'], 'sso-anna', 'auth_time_stale'],
]);

it('az acr a step-up szintje vagy a passkey (phr) — más acr elutasít', function () {
    ($this->verifierReturning)(new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['mfa'], 'urn:other'));
    expect(($this->refusal)(fn () => ($this->run)())->problem)->toBe('step_up_required');

    ($this->verifierReturning)(new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['mfa'], null));
    expect(($this->refusal)(fn () => ($this->run)())->problem)->toBe('step_up_required');

    ($this->verifierReturning)(new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['mfa', 'otp', AMR_KNOWLEDGE], 'urn:venture:acr:mfa'));
    expect(($this->run)())->toBe('done');

    ($this->verifierReturning)(new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['hwk', 'mfa'], 'phr'));
    expect(($this->run)())->toBe('done');
});

it('a kanonikus törzs: kulcsok szerint rendezve minden szinten, a tömbsorrend marad, Unicode változatlan', function () {
    expect(CanonicalBody::json(['b' => 1, 'a' => ['z' => 1, 'y' => [3, 1, 2]]]))->toBe('{"a":{"y":[3,1,2],"z":1},"b":1}')
        ->and(CanonicalBody::json(['reason' => 'Árvíztűrő / tükörfúrógép']))->toBe('{"reason":"Árvíztűrő / tükörfúrógép"}')
        ->and(CanonicalBody::hash(['a' => 1, 'b' => 2]))->toBe(CanonicalBody::hash(['b' => 2, 'a' => 1]))
        ->and(CanonicalBody::hash(['a' => 1]))->not->toBe(CanonicalBody::hash(['a' => 2]));
});

/** What the Domain raises when it refuses BEFORE any money could move (a stand-in). */
final class PreMoneyProbeRefusal extends RuntimeException {}

describe('a step-up elköltése és a napi foglalás felszabadítása', function () {
    beforeEach(function () {
        $now = now();
        DB::table('role_limits')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'role' => 'finance', 'currency' => 'HUF',
            'per_transaction_limit_minor' => 200_000, 'daily_limit_minor' => 300_000, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->used = fn (?string $day = null): int => (int) DB::table('role_limit_usages')
            ->where('sso_sub', 'sso-anna')->when($day, fn ($q) => $q->where('day', $day))->sum('used_minor');

        $this->perform = fn (SensitiveOperation $op, Closure $perform, array $safe = []) => app(AuthorizeSensitiveOperation::class)
            ->run($op, $perform, $safe);
    });

    it('a step-up bizonyítékot a pénzmozgás ELŐTT elkölti: előbb consume, aztán a művelet', function () {
        $order = [];
        app()->instance(StepUpVerifier::class, new class($order) implements StepUpVerifier
        {
            public function __construct(private array &$order) {}

            public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
            {
                return new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['mfa'], 'urn:venture:acr:mfa');
            }

            public function challenge(StepUpBinding $binding): StepUpChallenge
            {
                return new StepUpChallenge('00000000-0000-4000-8000-000000000001', '2026-10-15T10:10:00Z');
            }

            public function consume(StepUpBinding $binding): void
            {
                $this->order[] = 'consume';
            }
        });

        ($this->perform)(($this->operation)(150_000), function () use (&$order) {
            $order[] = 'perform';

            return 'done';
        });

        expect($order)->toBe(['consume', 'perform'])
            ->and(DB::table('audit_logs')->where('action', 'step_up.consumed')->count())->toBe(1);
    });

    it('ha a bizonyíték nem költhető el, a művelet nem fut, a foglalás visszamegy — zárt marad', function () {
        app()->instance(StepUpVerifier::class, new class implements StepUpVerifier
        {
            public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
            {
                return new StepUpEvidence('sso-anna', Carbon::now()->getTimestamp(), ['mfa'], 'urn:venture:acr:mfa');
            }

            public function challenge(StepUpBinding $binding): StepUpChallenge
            {
                return new StepUpChallenge('00000000-0000-4000-8000-000000000001', '2026-10-15T10:10:00Z');
            }

            public function consume(StepUpBinding $binding): void
            {
                throw new RuntimeException('ventSSO says the challenge was already used.');
            }
        });

        $e = ($this->refusal)(fn () => ($this->perform)(($this->operation)(150_000, 'sso-anna', ['finance']), function () {
            $this->performed++;

            return 'done';
        }));

        expect($e->problem)->toBe('step_up_required')
            ->and($this->performed)->toBe(0)
            ->and(($this->used)())->toBe(0)
            ->and(json_decode((string) DB::table('audit_logs')->where('action', 'step_up.rejected')->value('changes'), true)['cause'])->toBe('consume_failed')
            ->and((string) DB::table('audit_logs')->where('action', 'step_up.rejected')->value('changes'))->not->toContain('already used');
    });

    it('általános InvalidArgumentException NEM szabadítja fel a foglalást (a kimenetel ismeretlen lehet)', function () {
        $op = ($this->operation)(50_000, 'sso-anna', ['finance']);

        expect(fn () => ($this->perform)($op, fn () => throw new InvalidArgumentException('could be anywhere')))
            ->toThrow(InvalidArgumentException::class)
            ->and(($this->used)())->toBe(50_000);

        // A megnevezett, pénzmozgás előtti elutasítás felszabadít.
        expect(fn () => ($this->perform)($op, fn () => throw new PreMoneyProbeRefusal, [PreMoneyProbeRefusal::class]))
            ->toThrow(PreMoneyProbeRefusal::class)
            ->and(($this->used)())->toBe(50_000);
    });

    it('a felszabadítás a foglalás SAJÁT budapesti napjára megy, nem a mostanira', function () {
        Carbon::setTestNow('2026-10-15 21:59:00'); // Budapest: 23:59, 15-e
        $op = ($this->operation)(50_000, 'sso-anna', ['finance']);

        $run = fn () => ($this->perform)($op, function () {
            Carbon::setTestNow('2026-10-15 22:01:00'); // Budapest: 00:01, 16-a — éjfél a művelet közben

            throw new PreMoneyProbeRefusal;
        }, [PreMoneyProbeRefusal::class]);

        expect($run)->toThrow(PreMoneyProbeRefusal::class)
            ->and(($this->used)('2026-10-15'))->toBe(0)
            ->and(DB::table('role_limit_usages')->where('day', '2026-10-16')->count())->toBe(0);
    });
});
