<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->customers = app(Customers::class);
    $this->serviceClients = app(ServiceClients::class);

    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);
    $this->serviceClients->register('ventcookie', 'ventCookie', [], 'ventcookie', null, 'Anna');
    $this->serviceClients->register('ventsign', 'ventSign', [], 'ventsign', null, 'Anna');

    // A `customer_ref_prefix` csak a wizard packet 1 ÓTA kötelező `register()`-ben
    // (SHOULD #4) — egy LEGACY sor, ami ezt megelőzően jött létre, null
    // előtaggal maradt, és `register()` ma már nem tudna ilyet felvenni. Ez a
    // sor közvetlenül, a kontraktust megkerülve szimulálja azt a sort.
    active_service_client([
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

it('előtag nélküli service client NEM hozhat létre hivatkozással ügyfelet — zárva hibázik (Vemoa M3.4, 2026-10-23)', function () {
    // Eddig visszafelé kompatibilis átengedés volt: egy előtag nélküli
    // kliens BÁRMELYIK app nevében írhatott. A tulajdonos 2026-10-23-án
    // jóváhagyta a rés zárását; éles kliens ezt nem érinti, mert élesben
    // eddig egyetlen service token sem ment át (a fejlesztői ellenőrző
    // production alatt mindent elutasított).
    app(CurrentActor::class)->bind(AuditActor::serviceClient('legacy'));

    expect(fn () => $this->customers->create('Régi Kft.', null, 'akarmi:tenant_9'))
        ->toThrow(ExternalRefPrefixMismatch::class);
});

it('előtag nélküli service client egyetlen hivatkozott ügyfelet sem lát', function () {
    $existing = $this->customers->create('Rendszer Kft.', null, 'ventsign:tenant_7');

    app(CurrentActor::class)->bind(AuditActor::serviceClient('legacy'));

    expect($this->customers->findByExternalRef('ventsign:tenant_7'))->toBeNull()
        ->and($this->customers->visibleToCaller($existing->id))->toBeFalse();
});

it('előtaggal rendelkező kliens a saját előtagú ügyfelét látja, a másikét nem', function () {
    $own = $this->customers->create('Saját Kft.', null, 'ventcookie:tenant_3');
    $foreign = $this->customers->create('Idegen Kft.', null, 'ventsign:tenant_3');

    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    expect($this->customers->visibleToCaller($own->id))->toBeTrue()
        ->and($this->customers->visibleToCaller($foreign->id))->toBeFalse()
        ->and($this->customers->findByExternalRef('ventsign:tenant_3'))->toBeNull()
        ->and($this->customers->findByExternalRef('ventcookie:tenant_3')?->id)->toBe($own->id);
});

it('hivatkozás nélküli létrehozás sosem ütközik az előtaggal', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'));

    $customer = $this->customers->create('Hivatkozás nélkül');

    expect($customer->externalRef)->toBeNull();
});

it('egy SZEMÉLY (member) egy élő kliens előtagja alá létrehozhat ügyfelet', function () {
    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);

    $customer = $this->customers->create('Admin Kft.', null, 'ventsign:tenant_1');

    expect($customer->externalRef)->toBe('ventsign:tenant_1');
});

it('egy SZEMÉLY (member) nem találhat ki előtagot — csak élő kliensé lehet (Vemoa M3.4, 2026-10-23)', function () {
    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);

    expect(fn () => $this->customers->create('Admin Kft.', null, 'akarmi:tenant_1'))
        ->toThrow(ExternalRefPrefixMismatch::class);
});

it('egy visszavont kliens előtagja alá a SZEMÉLY sem hozhat létre ügyfelet', function () {
    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);
    $this->serviceClients->revoke('ventsign', 'ticket-1', 'Anna');

    expect(fn () => $this->customers->create('Admin Kft.', null, 'ventsign:tenant_2'))
        ->toThrow(ExternalRefPrefixMismatch::class);
});

it('egy SZEMÉLY (member) olvasáskor a teljes bérlőt látja — az admin felület az övé', function () {
    $existing = $this->customers->create('Rendszer Kft.', null, 'ventsign:tenant_8');

    app(CurrentActor::class)->bind(AuditActor::member('sso-admin'), ['admin']);

    expect($this->customers->visibleToCaller($existing->id))->toBeTrue()
        ->and($this->customers->findByExternalRef('ventsign:tenant_8')?->id)->toBe($existing->id);
});

it('a rendszer (nem kötött actor) sosem esik az előtag-ellenőrzés alá', function () {
    $customer = $this->customers->create('Rendszer Kft.', null, 'ventsign:tenant_1');

    expect($customer->externalRef)->toBe('ventsign:tenant_1');
});
