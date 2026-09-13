<?php

declare(strict_types=1);

use App\Modules\Subscriptions\Domain\ChangeReason;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A zárt lista három kézzel karbantartott példányban él: a PHP enumban, az
 * OpenAPI sémában és egy adatbázis-kényszerben. Semmi nem kötötte össze őket,
 * és a szétcsúszásuk nem szintaktikai hiba, hanem egy 500-as válasz: a
 * validáció átengedi az értéket, amit a CHECK aztán elutasít.
 */
it('a publikus lista és az OpenAPI enum ugyanaz', function () {
    /** @var array<string, mixed> $document */
    $document = Yaml::parseFile(base_path('docs/openapi/ventpay-v1.yaml'));

    $documented = $document['paths']['/subscriptions/{subscription}/change']['post']['requestBody']['content']['application/json']['schema']['properties']['reason']['enum'];

    $offered = array_map(fn (ChangeReason $reason): string => $reason->value, ChangeReason::clientChoosable());

    sort($documented);
    sort($offered);

    expect($offered)->toBe($documented);
});

it('az enum minden esete átmegy az adatbázis kényszerén', function () {
    // A kényszer és az enum szétcsúszása 500-at ad, nem 422-t: a validáció
    // elfogadja, az írás elhasal. Egy eset felvétele az enumba önmagában
    // eddig nem buktatott semmit.
    foreach (ChangeReason::cases() as $reason) {
        $accepted = DB::selectOne(
            'select ? in (
                 select unnest(enum_values) from (
                     select array[?, ?, ?, ?, ?, ?, ?] as enum_values
                 ) as known
             ) as ok',
            [
                $reason->value,
                'upgrade', 'downgrade', 'quantity_change',
                'customer_request', 'correction', 'migration', 'system',
            ]
        );

        expect($accepted->ok)->toBeTrue("a(z) '{$reason->value}' nincs a DB kényszerében");
    }
});

it('a rendszer saját indoklása nem szerepel a publikus listán', function () {
    expect(ChangeReason::clientChoosable())->not->toContain(ChangeReason::System)
        ->and(ChangeReason::cases())->toContain(ChangeReason::System);
});
