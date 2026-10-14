<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #23: a hitelesített webhook nem tudja megmondani, melyik bérlőé.
 * Ez a tábla mondja meg — és pont azért van az RLS határán kívül, mert a
 * kérdést kötés nélkül kell megválaszolni.
 */
beforeEach(function () {
    config()->set('ventpay.payments.driver', 'stripe');

    $this->context = app(TenantContext::class);
    $this->owners = app(GatewayObjectOwners::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
});

it('a hivatkozás a kötött bérlőé lesz, és kötés nélkül is olvasható', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    $this->context->forget();

    $owner = $this->owners->find('stripe', 'pi_alpha');

    expect($owner?->tenantId)->toBe($this->alpha->id)
        ->and($owner?->kind)->toBe(GatewayObjectKind::PaymentIntent);
});

it('ismeretlen hivatkozásra nem tippel', function () {
    expect($this->owners->find('stripe', 'pi_sosem_volt'))->toBeNull();
});

it('a szolgáltató is része a kérdésnek', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    // Enélkül az egyik szolgáltató hivatkozása felelne a másikéra, és a
    // válasszal egy session bérlőt kötnénk.
    expect($this->owners->find('masik_psp', 'pi_alpha'))->toBeNull();
});

it('ugyanazt a hivatkozást kétszer bejelentve nem lesz második sor', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    expect(DB::table('gateway_object_owners')->count())->toBe(1);
});

it('a MÁSIK bérlő bejegyzési kísérlete hangos, nem néma', function () {
    // Az M2.3-ban ez útvonal-választás volt; az M2.4 óta ez a sor dönti el,
    // kinek a könyvébe kerül egy pénzmozgás. Egy hibás sor (visszatöltés,
    // visszaállított dump, kézi javítás) csendben átteszi a mozgást: a jogos
    // tulajdonosnál egy számba, amit senki nem olvas, a sajátunknál pedig
    // „nálunk van, a szolgáltatónál nincs" — a valóság pontos ellentéte.
    Log::spy();

    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    $this->context->bind($this->beta->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    Log::shouldHaveReceived('error')->once();

    // Automatikus javítás nincs: lehet, hogy az ELSŐ bejegyzés a helyes.
    expect($this->owners->find('stripe', 'pi_alpha')?->tenantId)->toBe($this->alpha->id);
});

it('a saját ismételt bejegyzése viszont nem riaszt', function () {
    // Egy riasztás, ami a hétköznapi esetre is szól, olyan, mintha semmire
    // nem szólna — és a napi ismétlés itt a hétköznapi eset.
    Log::spy();

    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    Log::shouldNotHaveReceived('error');
});

it('a második bérlő nem szerzi meg az elsőét', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::PaymentIntent);

    $this->context->bind($this->beta->id, Mode::Test);
    $this->owners->claim('pi_alpha', GatewayObjectKind::Refund);

    expect($this->owners->find('stripe', 'pi_alpha')?->tenantId)->toBe($this->alpha->id);
});

it('üres hivatkozást nem jegyez be', function () {
    // A szolgáltató válaszában az azonosító hiányozhat; egy üres sztringre
    // kiadott sor később MINDEN üres hivatkozásra felelne.
    $this->context->bind($this->alpha->id, Mode::Test);
    $this->owners->claim('', GatewayObjectKind::PaymentIntent);

    expect(DB::table('gateway_object_owners')->count())->toBe(0);
});

it('az app role nem írhatja át és nem törölheti a tulajdonjogot', function () {
    foreach (['update', 'delete'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [config('ventpay.tenancy.app_role'), 'gateway_object_owners', $privilege]
        );

        expect($result->granted)->toBeFalse("gateway_object_owners: {$privilege} jog van");
    }
});
