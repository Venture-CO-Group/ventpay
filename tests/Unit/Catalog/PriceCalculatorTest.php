<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Pricing\PriceCalculator;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Catalog\Domain\Pricing\UnpriceableQuantity;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A spec 8.3 hat modellje. A sávos esetek példái szándékosan ugyanazokkal a
 * sávokkal és ugyanazzal a mennyiséggel futnak: a graduated és a volume
 * közti különbség az, ami elrontva csendben rossz számlát ad.
 */
function catalog_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function tiers(): array
{
    // 1–10: 100 / egység, 11–100: 80 / egység, 101–: 50 / egység
    return [
        new Tier(upTo: 10, unitAmountMinor: 100),
        new Tier(upTo: 100, unitAmountMinor: 80),
        new Tier(upTo: null, unitAmountMinor: 50),
    ];
}

beforeEach(function () {
    $this->calculator = new PriceCalculator;
    $this->huf = new Currency('HUF', 0);
});

it('a flat díj független a mennyiségtől', function (int $quantity) {
    $price = PriceDefinition::flat(catalog_huf(11_900));

    expect($this->calculator->total($price, $quantity)->amountMinor)->toBe(11_900);
})->with([1, 5, 1_000]);

it('a per_unit az egységár és a mennyiség szorzata', function () {
    $price = PriceDefinition::perUnit(catalog_huf(250));

    expect($this->calculator->total($price, 0)->amountMinor)->toBe(0)
        ->and($this->calculator->total($price, 7)->amountMinor)->toBe(1_750);
});

it('a tiered_graduated sávonként számol, halmozódva', function () {
    // 150 egység: 10 × 100 + 90 × 80 + 50 × 50 = 1000 + 7200 + 2500 = 10 700
    $price = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, tiers());

    expect($this->calculator->total($price, 150)->amountMinor)->toBe(10_700)
        // A sávhatáron pontosan: 10 × 100.
        ->and($this->calculator->total($price, 10)->amountMinor)->toBe(1_000)
        // Egy egységgel a határ fölött már a következő sáv ára jön.
        ->and($this->calculator->total($price, 11)->amountMinor)->toBe(1_080);
});

it('a tiered_volume az egész mennyiséget a legmagasabb elért sáv árán számolja', function () {
    // 150 egység: mind a 150 az 50-es sávon = 7500. Ugyanaz a sávtábla, mint
    // fent, és 3200-zal kevesebb — ezért nem mindegy, melyik modell fut.
    $price = PriceDefinition::tiered(PricingModel::TieredVolume, $this->huf, tiers());

    expect($this->calculator->total($price, 150)->amountMinor)->toBe(7_500)
        ->and($this->calculator->total($price, 10)->amountMinor)->toBe(1_000)
        ->and($this->calculator->total($price, 11)->amountMinor)->toBe(880);
});

it('a sávos modellek a sáv fix díját is hozzáadják', function () {
    $price = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
        new Tier(upTo: 10, unitAmountMinor: 100, flatAmountMinor: 500),
        new Tier(upTo: null, unitAmountMinor: 50, flatAmountMinor: 1_000),
    ]);

    // 20 egység: (500 + 10×100) + (1000 + 10×50) = 1500 + 1500 = 3000
    expect($this->calculator->total($price, 20)->amountMinor)->toBe(3_000);
});

it('a package a megkezdett csomagot is egész csomagként számolja', function () {
    // 1000 token / 50 000. 1001 token két csomag: a fél csomagot nem lehet
    // kiszolgálni, és a kerekítés lefelé ingyen tokent adna.
    $price = PriceDefinition::package(catalog_huf(50_000), packageSize: 1_000);

    expect($this->calculator->total($price, 1_000)->amountMinor)->toBe(50_000)
        ->and($this->calculator->total($price, 1_001)->amountMinor)->toBe(100_000)
        ->and($this->calculator->total($price, 0)->amountMinor)->toBe(0);
});

it('a metered a periódus végén aggregált mennyiséggel ugyanaz, mint a per_unit', function () {
    $price = PriceDefinition::metered(catalog_huf(3), meterKey: 'ai_credits');

    expect($this->calculator->total($price, 2_000)->amountMinor)->toBe(6_000);
});

it('negatív mennyiségre nem ad árat', function () {
    expect(fn () => $this->calculator->total(PriceDefinition::perUnit(catalog_huf(100)), -1))
        ->toThrow(UnpriceableQuantity::class);
});

it('sáv nélküli sávos árat nem fogad el', function () {
    expect(fn () => PriceDefinition::tiered(PricingModel::TieredVolume, $this->huf, []))
        ->toThrow(InvalidArgumentException::class);
});

it('a sávoknak növekvő, hézagmentes határai vannak', function () {
    expect(fn () => PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
        new Tier(upTo: 100, unitAmountMinor: 80),
        new Tier(upTo: 10, unitAmountMinor: 100),
    ]))->toThrow(InvalidArgumentException::class);
});

it('csak az utolsó sáv lehet végtelen', function () {
    expect(fn () => PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
        new Tier(upTo: null, unitAmountMinor: 80),
        new Tier(upTo: 100, unitAmountMinor: 100),
    ]))->toThrow(InvalidArgumentException::class);
});

it('a végtelen sáv nélküli sávos ár a legnagyobb sáv fölött hibázik', function () {
    // Nem az utolsó sáv árán számol tovább csendben: a katalógus hiányos, és
    // ezt meg kell tudni.
    $price = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
        new Tier(upTo: 10, unitAmountMinor: 100),
    ]);

    expect(fn () => $this->calculator->total($price, 11))->toThrow(UnpriceableQuantity::class);
});

it('a sávos összeg a sávonkénti részek összege — ezer véletlen mennyiségre', function () {
    // A referencia szándékosan naiv: minden egyes egységhez külön megkeresi a
    // saját sávját, és összeadja. Nem ugyanaz az algoritmus újragépelve —
    // egy elcsúszott sávhatár (inkluzív/exkluzív) a két oldalon másképp
    // csúszna el, tehát ez a teszt látja, az implementáció tükre nem látná.
    mt_srand(20260911);

    $price = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, tiers());

    $rateForUnit = function (int $unitIndex): int {
        // A hányadik egységet árazzuk (1-től): a sáv a felső határa szerint
        // fogja be.
        return match (true) {
            $unitIndex <= 10 => 100,
            $unitIndex <= 100 => 80,
            default => 50,
        };
    };

    for ($i = 0; $i < 1_000; $i++) {
        $quantity = mt_rand(0, 300);

        $expected = 0;

        for ($unit = 1; $unit <= $quantity; $unit++) {
            $expected += $rateForUnit($unit);
        }

        expect($this->calculator->total($price, $quantity)->amountMinor)->toBe($expected);
    }
});

it('a sáv fix díja csak akkor jár, ha a sávba esik egység', function () {
    // Nulla mennyiségnél a két modell könnyen eltér: a graduated azonnal
    // kilép, a volume viszont „eléri" az első sávot. Ugyanarra a nulla
    // használatra két különböző számla nem mehet ki.
    $tiers = [
        new Tier(upTo: 10, unitAmountMinor: 100, flatAmountMinor: 500),
        new Tier(upTo: null, unitAmountMinor: 50, flatAmountMinor: 1_000),
    ];

    $graduated = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, $tiers);
    $volume = PriceDefinition::tiered(PricingModel::TieredVolume, $this->huf, $tiers);

    expect($this->calculator->total($graduated, 0)->amountMinor)->toBe(0)
        ->and($this->calculator->total($volume, 0)->amountMinor)->toBe(0)
        // Egy egységnél már jár az első sáv fix díja, mindkét modellben.
        ->and($this->calculator->total($graduated, 1)->amountMinor)->toBe(600)
        ->and($this->calculator->total($volume, 1)->amountMinor)->toBe(600);
});

it('a graduated soha nem olcsóbb a volume-nál ugyanazon a sávtáblán', function () {
    // A két modell viszonya invariáns: a csökkenő sávárú táblán a volume a
    // kedvezőbb. Ha ez megfordul, valamelyik számítás rossz.
    mt_srand(20260912);

    $graduated = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, tiers());
    $volume = PriceDefinition::tiered(PricingModel::TieredVolume, $this->huf, tiers());

    for ($i = 0; $i < 200; $i++) {
        $quantity = mt_rand(0, 5_000);

        expect($this->calculator->total($graduated, $quantity)->amountMinor)
            ->toBeGreaterThanOrEqual($this->calculator->total($volume, $quantity)->amountMinor);
    }
});

it('az ár devizája végig ugyanaz marad', function () {
    $eur = new Currency('EUR', 2);
    $price = PriceDefinition::tiered(PricingModel::TieredVolume, $eur, tiers());

    expect($this->calculator->total($price, 50)->currency->code)->toBe('EUR');
});

it('a FELSŐ SÁVHATÁR INKLUZÍV — tulajdonosi döntés, 2026-09-19', function () {
    // HUMAN-QUEUE #13. Ez eddig a tesztek MELLÉKHATÁSA volt: a property-teszt
    // referencia-implementációja inkluzív határral számol, tehát a szabály
    // benne volt, csak nem mondta ki senki. Egy üzleti megállapodás, ami csak
    // egy másik teszt belsejéből olvasható ki, nem megállapodás.
    //
    // Amiben az ügyféllel megállapodunk: egy `1–10` sáv a TIZEDIK egységet még
    // tartalmazza; a tizenegyedik esik a következőbe. Ez az, amit egy `1–10`
    // alakban leírt ártábla jelent.
    $graduated = PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, tiers());

    // Tíz egység: mind az első sávban, 10 × 100.
    expect($this->calculator->total($graduated, 10)->amountMinor)->toBe(1_000);

    // A tizenegyedik az első, ami a második sávba esik: 10 × 100 + 1 × 80.
    expect($this->calculator->total($graduated, 11)->amountMinor)->toBe(1_080);

    // És a másik határon ugyanígy: a századik még 80-as, a százegyedik már 50-es.
    expect($this->calculator->total($graduated, 100)->amountMinor)->toBe(1_000 + 90 * 80)
        ->and($this->calculator->total($graduated, 101)->amountMinor)->toBe(1_000 + 90 * 80 + 50);

    // A volume-árazásnál a határ ugyanazt jelenti, csak az EGÉSZ mennyiség
    // kerül a befogó sáv egységárára.
    $volume = PriceDefinition::tiered(PricingModel::TieredVolume, $this->huf, tiers());

    expect($this->calculator->total($volume, 10)->amountMinor)->toBe(10 * 100)
        ->and($this->calculator->total($volume, 11)->amountMinor)->toBe(11 * 80);
});
