<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Minden adapter képességlistája MEGNEVEZETT képességekből áll.
 *
 * Valódi hibából: a Számlázz.hu adapter `nav_report`-ot sorolt fel, a névlista
 * `nav_reporting`-ot ismer — vagyis a `capabilities()` minden hívása kivételt
 * dobott. Egyetlen teszt sem hívta meg, tehát a hiba a `INVOICING_LIVE`
 * felkapcsolása után derült volna ki, az első olyan kérdésnél, hogy „tud-e ez
 * a szolgáltató sztornózni".
 */
it('minden invoicer képességlistája felépíthető', function (string $driver) {
    config()->set('ventpay.invoicing.driver', $driver);
    config()->set('ventpay.live.invoicing', $driver !== 'null');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.hu/szamla/');
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt');

    $context = app(TenantContext::class);
    $context->bind(Tenant::create(['slug' => 'alpha-'.$driver, 'name' => 'Alpha', 'timezone' => 'UTC'])->id, Mode::Live);

    app()->forgetInstance(Invoicer::class);

    $capabilities = app(Invoicer::class)->capabilities();

    expect($capabilities)->toBeInstanceOf(InvoicerCapabilities::class);

    // És amit ígér, azt a névlista ismeri — különben a konstruktor dobott
    // volna, ami pont a fenti hiba.
    foreach (InvoicerCapabilities::NAMES as $name) {
        expect($capabilities->supports($name))->toBeBool();
    }
})->with(['null', 'szamlazz']);
