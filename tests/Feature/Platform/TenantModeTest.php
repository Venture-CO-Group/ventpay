<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U2a (ADR 0004): a mód a tenant mellett a kontextusban él, és a munkamenet
 * változójába is kerül — az U2b RLS-policyje ezt olvassa majd.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
});

afterEach(fn () => $this->context->forget());

function session_mode(): string
{
    return (string) DB::selectOne("select current_setting('ventpay.livemode', true) as v")->v;
}

it('a mód kötelező paraméter: a bind és a runFor sem ad alapértéket (U2b)', function () {
    // Az U2a átmeneti alapértéke (a telepítés módja) megszűnt: minden hívó
    // dönt, és egy elfelejtett mód fordításkor bukik, nem csendes nulla sor.
    foreach (['bind' => 1, 'runFor' => 2] as $method => $position) {
        $parameter = (new ReflectionMethod(TenantContext::class, $method))->getParameters()[$position];

        expect($parameter->getName())->toBe('mode')
            ->and($parameter->isOptional())->toBeFalse()
            ->and($parameter->allowsNull())->toBeFalse();
    }
});

it('PAYMENTS_LIVE mellett is a megadott mód köt, nem a telepítésé', function () {
    config()->set('ventpay.live.payments', true);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect($this->context->mode())->toBe(Mode::Test)
        ->and(session_mode())->toBe('false');
});

it('a megadott mód felülírja a telepítés módját', function () {
    config()->set('ventpay.live.payments', false);

    $this->context->bind($this->tenant->id, Mode::Live);

    expect($this->context->mode())->toBe(Mode::Live)
        ->and(session_mode())->toBe('true');
});

it('a runFor a végén visszaállítja az előző tenantot ÉS az előző módot, kivétel esetén is', function () {
    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $inside = $this->context->runFor($other->id, fn (): array => [$this->context->id(), $this->context->mode(), session_mode()], Mode::Live);

    expect($inside)->toBe([$other->id, Mode::Live, 'true'])
        ->and($this->context->id())->toBe($this->tenant->id)
        ->and($this->context->mode())->toBe(Mode::Test)
        ->and(session_mode())->toBe('false');

    expect(fn () => $this->context->runFor($other->id, fn () => throw new RuntimeException('x'), Mode::Live))
        ->toThrow(RuntimeException::class);

    expect($this->context->mode())->toBe(Mode::Test)
        ->and(session_mode())->toBe('false');
});

it('a forget a módot is törli a munkamenetből', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    $this->context->forget();

    expect(session_mode())->toBe('')
        ->and(fn () => $this->context->mode())->toThrow(TenantContextMissing::class);
});

it('a Mode a boolean livemode-ból és vissza egyértelmű', function () {
    expect(Mode::fromLivemode(true))->toBe(Mode::Live)
        ->and(Mode::fromLivemode(false))->toBe(Mode::Test)
        ->and(Mode::Live->isLive())->toBeTrue()
        ->and(Mode::Test->isLive())->toBeFalse();
});
