<?php

declare(strict_types=1);

use App\Modules\Integrations\Application\Abandon;
use App\Modules\Integrations\Application\ChooseScopes;
use App\Modules\Integrations\Application\Complete;
use App\Modules\Integrations\Application\MarkAwaitingVentsso;
use App\Modules\Integrations\Application\RegisterClient;
use App\Modules\Integrations\Application\RegisterEndpoint;
use App\Modules\Integrations\Application\RevealKey;
use App\Modules\Integrations\Application\RunProbe;
use App\Modules\Integrations\Application\StartSetup;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\RevealedSigningKey;
use App\Modules\Integrations\Domain\SetupState;
use Illuminate\Support\Carbon;

/**
 * One action per step (ADR 0003 §2 task list), each a thin seam onto
 * `IntegrationSetups` — the module's own Domain contract. NOT what the admin
 * screens call: a controller outside this module may depend only on the
 * Domain layer (`ModuleBoundariesTest`), never on `Integrations\Application`,
 * so `App\Modules\Admin\Http\Controllers\IntegrationSetupStepsController`
 * calls `IntegrationSetups` directly. These classes are the seam this
 * module's own future callers (a console command, a queued job) would use
 * instead of reaching past the contract — proven here to do exactly what
 * their name says, and nothing else.
 */
function fake_setup(): IntegrationSetup
{
    return new IntegrationSetup(
        id: 'setup-1',
        state: SetupState::Named,
        version: 1,
        appName: 'ventCookie',
        customerRefPrefix: 'ventcookie',
        scopes: [],
        planAllowList: null,
        serviceClientId: null,
        webhookEndpointId: null,
        eventNames: [],
        signingKeyVersion: null,
        signingKeyRevealedAt: null,
        probeOutcome: null,
        completedAt: null,
        abandonedAt: null,
        abandonReason: null,
        createdAt: Carbon::now(),
    );
}

it('StartSetup a start()-ot hívja, ugyanazokkal a paraméterekkel', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('start')->once()->with('ventCookie', 'ventcookie', 'Anna')->andReturn(fake_setup());

    expect((new StartSetup($setups))('ventCookie', 'ventcookie', 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('ChooseScopes a chooseScopes()-ot hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('chooseScopes')->once()
        ->with('setup-1', 1, ['tokens.read'], null, 'Anna')->andReturn(fake_setup());

    expect((new ChooseScopes($setups))('setup-1', 1, ['tokens.read'], null, 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('RegisterClient a registerClient()-et hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('registerClient')->once()
        ->with('setup-1', 2, 'ventcookie', 'Anna')->andReturn(fake_setup());

    expect((new RegisterClient($setups))('setup-1', 2, 'ventcookie', 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('RegisterEndpoint a registerEndpoint()-et hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('registerEndpoint')->once()
        ->with('setup-1', 3, 'https://consumer.test', ['subscription.changed'], null, 'Anna')
        ->andReturn(fake_setup());

    expect((new RegisterEndpoint($setups))('setup-1', 3, 'https://consumer.test', ['subscription.changed'], null, 'Anna'))
        ->toBeInstanceOf(IntegrationSetup::class);
});

it('RevealKey a revealKey()-t hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $revealed = new RevealedSigningKey('secret', fake_setup());
    $setups->shouldReceive('revealKey')->once()->with('setup-1', 4, 'Anna')->andReturn($revealed);

    expect((new RevealKey($setups))('setup-1', 4, 'Anna'))->toBe($revealed);
});

it('RunProbe a runProbe()-ot hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('runProbe')->once()->with('setup-1', 5, 'Anna')->andReturn(fake_setup());

    expect((new RunProbe($setups))('setup-1', 5, 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('MarkAwaitingVentsso a markAwaitingVentsso()-ot hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('markAwaitingVentsso')->once()->with('setup-1', 6, 'Anna')->andReturn(fake_setup());

    expect((new MarkAwaitingVentsso($setups))('setup-1', 6, 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('Complete a complete()-et hívja', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('complete')->once()->with('setup-1', 7, 'owner-anna')->andReturn(fake_setup());

    expect((new Complete($setups))('setup-1', 7, 'owner-anna'))->toBeInstanceOf(IntegrationSetup::class);
});

it('Abandon az abandon()-t hívja, az indoklással', function () {
    $setups = Mockery::mock(IntegrationSetups::class);
    $setups->shouldReceive('abandon')->once()
        ->with('setup-1', 2, 'Meggondolta magát.', 'Anna')->andReturn(fake_setup());

    expect((new Abandon($setups))('setup-1', 2, 'Meggondolta magát.', 'Anna'))->toBeInstanceOf(IntegrationSetup::class);
});
