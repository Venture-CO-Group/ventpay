<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->customers = app(Customers::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->customerId = $this->customers->create('Kovács Bt.', 'szamla@kovacsbt.test', 'ventos:42')->id;
});

it('az ügyfél a külső hivatkozásával kereshető vissza', function () {
    expect($this->customers->find($this->customerId)->externalRef)->toBe('ventos:42');
});

it('a külső hivatkozás az ügyfél azonosítója alapján is lekérdezhető', function () {
    // A `entitlement.changed` és a `subscription.*` kibocsátók ezt olvassák:
    // ők a MI azonosítónkat ismerik, és a fogyasztó app hivatkozását kell
    // mellétenniük ahhoz, hogy a fogyasztó app tudja, melyik saját bérlőjét
    // frissítse.
    expect($this->customers->externalRefOf($this->customerId))->toBe('ventos:42');
});

it('hivatkozás nélküli ügyfélre null-t ad, nem üres sztringet', function () {
    $id = $this->customers->create('Nincs hivatkozás Kft.')->id;

    expect($this->customers->externalRefOf($id))->toBeNull();
});

it('a külső hivatkozás tenantonként egyedi', function () {
    expect(fn () => $this->customers->create('Másik', null, 'ventos:42'))
        ->toThrow(QueryException::class);
});

it('a külső hivatkozás formátuma app-előtag:opak-azonosító — szabad szöveget nem fogad el', function () {
    // A `customer_ref` (M6 family-integration) az egyetlen kulcs, amivel egy
    // fogyasztó app a saját eseményeit felismeri — előtag nélkül nem
    // különböztethető meg egy másik appétól, ha egy bérlőn kettő is fut.
    expect(fn () => $this->customers->create('Rossz Kft.', null, 'nincs-előtag'))
        ->toThrow(InvalidArgumentException::class);
});

it('a külső hivatkozásban NEM lehet kukac — az e-mail cím személyes adat, nem opak azonosító', function () {
    expect(fn () => $this->customers->create('Email Kft.', null, 'ventstudio:anna@example.test'))
        ->toThrow(InvalidArgumentException::class);
});

it('az elutasított külső hivatkozás NEM kerül a hibaüzenetbe — az éppen személyes adat lehet', function () {
    // Az üzenet naplóba, failed_jobs-ba és hibajelentésbe megy: amit a
    // formátum-ellenőrzés elutasít, az tipikusan egy e-mail cím vagy név.
    try {
        $this->customers->create('Email Kft.', null, 'ventstudio:anna@example.test');
        $this->fail('The reference should have been refused.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->not->toContain('anna@example.test')
            ->and($e->getMessage())->not->toContain('anna');
    }
});

it('a külső hivatkozás üresen és kettőspont nélkül is elutasított', function () {
    expect(fn () => $this->customers->create('Üres Kft.', null, ''))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->customers->create('Kettőspont Nélkül Kft.', null, 'ventstudio'))
        ->toThrow(InvalidArgumentException::class);
});

it('elfogadja a szabályos app-előtag:opak-azonosító alakot', function () {
    expect($this->customers->create('Rendben Kft.', null, 'ventcookie:tenant_42')->externalRef)
        ->toBe('ventcookie:tenant_42');
});

it('egy záró sortörést elutasít — `$` helyett `\z` (SHOULD #5 review)', function () {
    // PCRE `$`-ja a záró sortörés ELŐTT is illeszkedik, nem csak a string
    // valódi végén — `\z` nélkül `"ventcookie:tenant_42\n"` átment volna
    // ezen az ellenőrzésen.
    expect(fn () => $this->customers->create('Sortörés Kft.', null, "ventcookie:tenant_42\n"))
        ->toThrow(InvalidArgumentException::class);
});

it('hivatkozás nélkül (null) továbbra sem kell format-ellenőrzés', function () {
    expect($this->customers->create('Nincs Hivatkozás Kft.', null, null)->externalRef)->toBeNull();
});

it('cím nélkül nincs számlázási ország', function () {
    // A Tax modul döntési fája ezen indul (spec 11.1), és a „nem tudjuk"
    // nem ugyanaz, mint a „belföldi".
    expect($this->customers->billingCountry($this->customerId))->toBeNull();
});

it('a számlázási profil a címhez köti az országot', function () {
    $addressId = $this->customers->setBillingAddress($this->customerId, 'HU', '1052', 'Budapest', 'Váci utca 1.');
    $this->customers->setBillingProfile($this->customerId, 'HUF', billingAddressId: $addressId);

    expect($this->customers->billingCountry($this->customerId))->toBe('HU');
});

it('a számlaposta a feliratkozáskori e-mailre esik vissza, ha nincs profil-cím beállítva', function () {
    // A Dunning egyetlen forrásból olvassa a címzettet (Platform Domainen
    // át nem lép), tehát ennek a metódusnak KELL válaszolnia, amikor csak a
    // create()-kori e-mail létezik.
    expect($this->customers->billingEmail($this->customerId))->toBe('szamla@kovacsbt.test');
});

it('a számlázási profil invoice_email-je előnyt élvez a feliratkozáskori címmel szemben', function () {
    $addressId = $this->customers->setBillingAddress($this->customerId, 'HU', '1052', 'Budapest', 'Váci utca 1.');
    $this->customers->setBillingProfile($this->customerId, 'HUF', billingAddressId: $addressId, invoiceEmail: 'szamlazas@kovacsbt.test');

    expect($this->customers->billingEmail($this->customerId))->toBe('szamlazas@kovacsbt.test');
});

it('e-mail nélküli ügyfélre null-t ad, nem üres sztringet', function () {
    $id = $this->customers->create('Nincs e-mail Kft.')->id;

    expect($this->customers->billingEmail($id))->toBeNull();
});

it('elfelejtett ügyfélre null-t ad — a forget() mindkét mezőt kiüríti', function () {
    $this->customers->forget($this->customerId);

    expect($this->customers->billingEmail($this->customerId))->toBeNull();
});

it('nem ISO országkódot nem fogad el', function () {
    expect(fn () => $this->customers->setBillingAddress($this->customerId, 'Magyarország'))
        ->toThrow(InvalidArgumentException::class);
});

it('az adóazonosító validálatlanul kerül be', function () {
    // A VIES-ellenőrzés külön aktus, saját dátummal. Az „ellenőrizetlen" nem
    // lehet megkülönböztethetetlen az „ellenőrzött és érvényes"-től.
    $id = $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU12345678', 'HU');

    expect(DB::table('tax_identities')->where('id', $id)->value('validated_at'))->toBeNull();
});

it('ugyanabból a fajtából egy adóazonosító van', function () {
    $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU12345678', 'HU');
    $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU87654321', 'HU');

    expect(DB::table('tax_identities')->where('customer_id', $this->customerId)->count())->toBe(1)
        ->and(DB::table('tax_identities')->where('customer_id', $this->customerId)->value('value'))
        ->toBe('HU87654321');
});

it('egy ügyfélnek egy számlázási profilja van', function () {
    $this->customers->setBillingProfile($this->customerId, 'HUF');
    $this->customers->setBillingProfile($this->customerId, 'EUR');

    expect(DB::table('customer_billing_profiles')->where('customer_id', $this->customerId)->count())->toBe(1)
        ->and(DB::table('customer_billing_profiles')->where('customer_id', $this->customerId)->value('currency'))
        ->toBe('EUR');
});

it('másik tenant ügyfeléhez nem lehet címet írni', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(fn () => $this->customers->setBillingAddress($this->customerId, 'HU'))
        ->toThrow(InvalidArgumentException::class);
});

it('az auditsor az országot viszi, az utcát nem', function () {
    // Az audit nyolc évig áll és nem törölhető; egy címjegyzék nem való bele.
    $this->customers->setBillingAddress($this->customerId, 'HU', '1052', 'Budapest', 'Váci utca 1.');

    $changes = (string) DB::table('audit_logs')->where('action', 'customer.address_added')->value('changes');

    expect($changes)->toContain('HU')->not->toContain('Váci utca');
});

it('az ügyfél nevét sem írja az auditba', function () {
    $changes = (string) DB::table('audit_logs')->where('action', 'customer.created')->value('changes');

    expect($changes)->not->toContain('Kovács');
});

it('az adóazonosító azonosítója a javításkor sem változik', function () {
    // A bizonylatra kerülő hivatkozásnak stabilnak kell lennie, a „mikor
    // rögzítettük" pedig a VIES-döntés bemenete — az `updateOrInsert` mindkettőt
    // újraírta, és a profil idegen kulcsát is eltörte volna.
    $first = $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU12345678', 'HU');
    $before = DB::table('tax_identities')->where('id', $first)->first();

    $second = $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU87654321', 'HU');

    $after = DB::table('tax_identities')->where('id', $first)->first();

    expect($second)->toBe($first)
        ->and($after->created_at)->toBe($before->created_at)
        ->and($after->value)->toBe('HU87654321');
});

it('a profilhoz kötött adóazonosító javítása nem töri el a hivatkozást', function () {
    $taxId = $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU12345678', 'HU');
    $this->customers->setBillingProfile($this->customerId, 'HUF', taxIdentityId: $taxId);

    $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU87654321', 'HU');

    expect(DB::table('customer_billing_profiles')->where('customer_id', $this->customerId)->value('tax_identity_id'))
        ->toBe($taxId);
});

it('az új adószám újra ellenőrizetlen', function () {
    // Egy kicserélt szám nem örökölheti az előző VIES-igazolását.
    $id = $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU12345678', 'HU');
    DB::table('tax_identities')->where('id', $id)->update(['validated_at' => now()]);

    $this->customers->setTaxIdentity($this->customerId, 'eu_vat', 'HU87654321', 'HU');

    expect(DB::table('tax_identities')->where('id', $id)->value('validated_at'))->toBeNull();
});

it('a számlázási profil azonosítója sem változik szerkesztéskor', function () {
    $first = $this->customers->setBillingProfile($this->customerId, 'HUF');
    $second = $this->customers->setBillingProfile($this->customerId, 'EUR');

    expect($second)->toBe($first);
});
