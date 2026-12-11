<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Infrastructure\ClientBootstrap;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * CONNECT_LIVE (ADR 0012 10.): kikapcsolva soha nem boot-hiba — az éles világ
 * futásidőben utasít el (MerchantsApiTest). Boot-hiba csak az
 * ellentmondás: a Connect a platform élő kulcsán fut, amit csak a
 * PAYMENTS_LIVE enged.
 */

function connect_boot(array $env): Process
{
    $process = new Process(['php', 'artisan', 'list', '--raw'], base_path(), ['APP_ENV' => 'testing'] + $env);
    $process->run();

    return $process;
}

it('a valódi boot bukik CONNECT_LIVE=true és PAYMENTS_LIVE=false mellett', function () {
    $process = connect_boot(['PAYMENTS_LIVE' => 'false', 'CONNECT_LIVE' => 'true']);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput().$process->getOutput())->toContain('CONNECT_LIVE is on while PAYMENTS_LIVE is off');
});

it('a valódi boot rendben, ha a Connect ki van kapcsolva', function () {
    expect(connect_boot(['PAYMENTS_LIVE' => 'false', 'CONNECT_LIVE' => 'false'])->isSuccessful())->toBeTrue();
});

it('a verify-deployment is megszólal az ellentmondásra', function () {
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);

    config()->set('ventpay.live.connect', true);
    config()->set('ventpay.live.payments', false);
    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('CONNECT_LIVE is on while PAYMENTS_LIVE is off')
        ->assertFailed();
});

it('a client_bootstrap verziózott base64url blob: kódolás és visszafejtés ugyanazt adja, paddinget és + / jelet nem tartalmaz', function () {
    $session = new AccountSessionResult(
        component: 'null',
        secret: 'null_session_'.str_repeat('a', 24).'?>~~',
        publicKey: null,
        expiresAt: Carbon::parse('2026-12-12T10:00:00Z'),
    );

    $blob = ClientBootstrap::encode($session);

    expect($blob)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(ClientBootstrap::decode($blob))->toBe([
            'v' => 1, 'c' => 'null', 's' => 'null_session_'.str_repeat('a', 24).'?>~~', 'k' => null, 'e' => 1797069600,
        ]);
});
