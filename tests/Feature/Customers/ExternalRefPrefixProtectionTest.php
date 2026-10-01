<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Http\Problem\ProblemRenderer;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Request;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * ADR 0003 "Előtag-védelem": a wizard egy bérlőn belül lehetővé teszi, hogy
 * több család-app is fusson, és mindegyik a saját `customer_ref`-előtagja
 * alá hozzon létre ügyfelet. Enélkül bármelyik service client bármelyik
 * másik app nevében hozhatna létre ügyfelet.
 *
 * Ma nincs `/v1` végpont, ami `Customers::create()`-et hívná egy service
 * client nevében — ezért ez a teszt a kontraktust közvetlenül hívja, a
 * jövőbeli hívó (a wizard, vagy bármelyik endpoint) helyén.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'pfx-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);
    $this->customers = app(Customers::class);
    $this->serviceClients = app(ServiceClients::class);

    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);
    $this->serviceClients->register('ventcookie', 'ventCookie', [], 'ventcookie', null, 'Anna');
    $this->serviceClients->register('ventsign', 'ventSign', [], 'ventsign', null, 'Anna');

    // A `customer_ref_prefix` csak a wizard packet 1 ÓTA kötelező `register()`-ben
    // (SHOULD #4) — egy LEGACY sor, ami ezt megelőzően jött létre, null
    // előtaggal maradt, és `register()` ma már nem tudna ilyet felvenni. Ez a
    // sor közvetlenül, a kontraktust megkerülve szimulálja azt a sort.
    ServiceClient::create([
        'client_id' => 'legacy',
        'name' => 'Legacy client',
        'scopes' => [],
        'customer_ref_prefix' => null,
        'plan_allow_list' => null,
        'credential_status' => 'active',
    ]);
});

afterEach(fn () => app(CurrentActor::class)->forget());

it('a saját előtaggal létrehozott ügyfél sikerül', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    $customer = $this->customers->create('Kovács Bt.', null, 'ventcookie:tenant_1');

    expect($customer->externalRef)->toBe('ventcookie:tenant_1');
});

it('idegen előtaggal elutasítja — egy app nem hozhat létre ügyfelet egy másik app nevében', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    expect(fn () => $this->customers->create('Kovács Bt.', null, 'ventsign:tenant_1'))
        ->toThrow(ExternalRefPrefixMismatch::class);
});

it('a 422 problem a hivatkozás értékét nem visszhangozza', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    try {
        $this->customers->create('Kovács Bt.', null, 'ventsign:tenant_1');
        $this->fail('ExternalRefPrefixMismatch-ot vártunk.');
    } catch (ExternalRefPrefixMismatch $e) {
        expect($e->problemType())->toBe('external-ref-prefix-mismatch');

        $response = ProblemRenderer::render($e, Request::create('/v1/x', 'POST', server: ['HTTP_ACCEPT' => 'application/json']));

        expect($response?->getStatusCode())->toBe(422);
        $body = (string) $response?->getContent();
        expect($body)->not->toContain('tenant_1')
            ->and($body)->toContain('external-ref-prefix-mismatch');
    }
});

it('előtag nélküli service client változatlanul hozhat létre bármilyen hivatkozást — visszafelé kompatibilis', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('legacy'));

    $customer = $this->customers->create('Régi Kft.', null, 'akarmi:tenant_9');

    expect($customer->externalRef)->toBe('akarmi:tenant_9');
});

it('hivatkozás nélküli létrehozás sosem ütközik az előtaggal', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    $customer = $this->customers->create('Hivatkozás nélkül');

    expect($customer->externalRef)->toBeNull();
});

it('egy SZEMÉLY (member) actor sosem esik az előtag-ellenőrzés alá', function () {
    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);

    $customer = $this->customers->create('Admin Kft.', null, 'ventsign:tenant_1');

    expect($customer->externalRef)->toBe('ventsign:tenant_1');
});

it('a rendszer (nem kötött actor) sosem esik az előtag-ellenőrzés alá', function () {
    $customer = $this->customers->create('Rendszer Kft.', null, 'ventsign:tenant_1');

    expect($customer->externalRef)->toBe('ventsign:tenant_1');
});
