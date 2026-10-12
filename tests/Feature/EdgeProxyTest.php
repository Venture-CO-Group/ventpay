<?php

declare(strict_types=1);

/**
 * A trust boxon a TLS az edge Caddy-n végződik: az X-Forwarded-* fejlécet
 * csak tőle hisszük el, és élesben minden abszolút URL az APP_URL-ből épül.
 */
it('a megbízható edge-től jövő X-Forwarded-Proto https URL-t ad', function () {
    config()->set('ventpay.trusted_proxies', ['10.9.9.9/32']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'pay.example'])
        ->get('/auth/login')
        ->assertStatus(503); // no issuer here; what matters is below

    expect(request()->isSecure())->toBeTrue();
});

it('idegen címről a fejlécet nem hisszük el', function () {
    config()->set('ventpay.trusted_proxies', ['10.9.9.9/32']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/up');

    expect(request()->isSecure())->toBeFalse();
});

it('üres lista senkit nem hisz el', function () {
    config()->set('ventpay.trusted_proxies', []);

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/up');

    expect(request()->isSecure())->toBeFalse();
});

it('az X-Forwarded-Prefix-et nem hisszük el az edge-től sem', function () {
    config()->set('ventpay.trusted_proxies', ['10.9.9.9/32']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->withHeaders(['X-Forwarded-Prefix' => '@evil.example'])
        ->get('/up');

    expect(url('/x'))->not->toContain('evil');
});
