<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\ConfirmedCustomerCountry;
use App\Modules\Tax\Domain\Contracts\CustomerEvidence;
use App\Modules\Tax\Domain\EvidenceKind;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The country a price is resolved for comes from the SAME evidence the tax
 * decision gathers (ADR 0008 5.): the billing address, the card's issuing
 * country, the country the mandate was accepted from.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->customers = app(Customers::class);
    $this->customerId = $this->customers->create('Müller GmbH')->id;

    $address = $this->customers->setBillingAddress($this->customerId, 'DE', '10115', 'Berlin', 'Straße 1');
    $this->customers->setBillingProfile($this->customerId, 'EUR', $address, null);

    // The real contract, the real rows: the evidence is what the Payments
    // module itself reports for the method that would be charged.
    $this->withCard = function (?string $cardCountry, ?string $mandateCountry, ?string $customer = null): void {
        $payments = app(Payments::class);
        $method = $payments->storePaymentMethod($customer ?? $this->customerId, 'pm_'.Str::random(8), 'visa', '4242', $cardCountry);

        if ($mandateCountry !== null) {
            $payments->acceptMandate($method->id, 'v1', 'I agree.', $mandateCountry);
        }
    };
});

it('a számlázási cím egyedül nem megerősített ország', function () {
    expect(app(ConfirmedCustomerCountry::class)->for($this->customerId))->toBeNull();
});

it('a kártya csak a mandátumával együtt használható — mandátum nélkül a kártya országa nem bizonyíték', function () {
    // `usablePaymentMethodFor()`: a method with no live mandate is not the one that would be charged.
    ($this->withCard)('DE', null);

    expect(app(ConfirmedCustomerCountry::class)->for($this->customerId))->toBeNull();
});

it('a cím, a kártya és a mandátum országa együtt megerősít', function () {
    ($this->withCard)('DE', 'DE');

    expect(app(ConfirmedCustomerCountry::class)->for($this->customerId))->toBe('DE');
});

it('a cím és a mandátum országa együtt megerősít', function () {
    ($this->withCard)(null, 'DE');

    expect(app(ConfirmedCustomerCountry::class)->for($this->customerId))->toBe('DE');
});

it('az ellentmondó kártya-ország null — a cím nem nyer', function () {
    ($this->withCard)('HU', 'DE');

    expect(app(ConfirmedCustomerCountry::class)->for($this->customerId))->toBeNull();
});

it('cím nélküli ügyfélnek nincs országa', function () {
    $bare = $this->customers->create('Cím nélkül')->id;
    ($this->withCard)('DE', 'DE', $bare);

    expect(app(ConfirmedCustomerCountry::class)->for($bare))->toBeNull();
});

it('a bizonyítékot az adómotor és az ár-feloldás UGYANAZ a forrás adja, ugyanabban a sorrendben', function () {
    ($this->withCard)('DE', 'DE');

    $kinds = array_map(
        fn ($evidence): EvidenceKind => $evidence->kind,
        app(CustomerEvidence::class)->gather($this->customerId),
    );

    expect($kinds)->toBe([EvidenceKind::BillingAddress, EvidenceKind::PaymentMethodCountry, EvidenceKind::IpCountry]);
});
