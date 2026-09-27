<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * A kulcsbetöltés. Parancs és nem seeder: a #45 szerint a kulcsok betöltése
 * emberi aktus, forrásmegjelöléssel — egy seeder csendben lefutna a CI-ben, és
 * a kulcstábla úgy nézne ki, mintha a repó döntené el, mennyi az ÁFA.
 */
it('megerősítés nélkül nem tölt be semmit', function () {
    $this->artisan('ventpay:load-tax-rates')
        ->expectsConfirmation('Load them anyway?', 'no')
        ->assertFailed();

    expect($this->ownedTaxRates()->count())->toBe(0);
});

it('betölti a tagállami standard kulcsokat, forrásmegjelöléssel', function () {
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();

    expect($this->ownedTaxRates()->count())->toBe(27)
        ->and($this->ownedTaxRates()->where('country', 'HU')->value('rate_bps'))->toBe(2_700)
        ->and($this->ownedTaxRates()->where('country', 'DE')->value('rate_bps'))->toBe(1_900);

    // A forrás kimondja, hogy a szám még NINCS megerősítve. A motor ezt nem
    // tudja megkülönböztetni — csak ember.
    expect((string) $this->ownedTaxRates()->where('country', 'HU')->value('source'))
        ->toContain('NEM SZAKMAI ADÓTANÁCSADÓI VÉLEMÉNY');
});

it('kétszer futtatva nem ír felül semmit', function () {
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])
        ->expectsOutputToContain('27 already on file')
        ->assertSuccessful();

    expect($this->ownedTaxRates()->count())->toBe(27);
});

it('egy MÁR MEGLÉVŐ kulcsot nem cserél le', function () {
    // Egy kézzel, adótanácsadó után betöltött sort ez a parancs nem írhat felül:
    // a helyesbítés a régi ablak lezárása és egy új sor, nem csendes csere.
    $existing = $this->loadTaxRate('DE', 'standard', 1_700);

    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();

    expect($this->ownedTaxRates()->where('country', 'DE')->count())->toBe(1)
        ->and($this->ownedTaxRates()->where('id', $existing)->value('rate_bps'))->toBe(1_700);
});

it('a betöltés után a belföldi rövidítés feltevése ÁLL', function () {
    // A magyar 27% a legmagasabb a betöltöttek közül, tehát aki kitalál egy
    // magyar adószámot, TÖBB adót fizet — ezen áll a VIES nélküli belföldi ág.
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();
    $this->artisan('ventpay:check-tax-rates')->assertSuccessful();
});

it('és ha egyszer NEM állna, a betöltés maga szól', function () {
    // Egy magasabb külföldi kulcs a táblában: a parancs nem sikerrel zár.
    $this->loadTaxRate('AT', 'standard', 2_900);

    $this->artisan('ventpay:load-tax-rates', ['--force' => true])
        ->expectsOutputToContain('AT standard 2900 > HU 2700')
        ->assertFailed();
});

it('a kulcsok mind értelmes tartományban vannak', function () {
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();

    foreach ($this->ownedTaxRates()->get() as $rate) {
        expect((int) $rate->rate_bps)->toBeGreaterThanOrEqual(1_500)
            ->and((int) $rate->rate_bps)->toBeLessThanOrEqual(2_800)
            // Egész százalék vagy fél százalék — nincs uniós standard kulcs,
            // ami ennél finomabb lenne, és egy elcsúszott tizedes így kiderül.
            ->and((int) $rate->rate_bps % 50)->toBe(0);
    }

    expect(DB::connection('pgsql_owner')->table('tax_rates')->distinct()->count('country'))->toBe(27);
});

it('a kulcsok az ÉRVÉNYESSÉGI ABLAKUKKAL együtt kerülnek be', function () {
    // A bizonylat a kulcssort hivatkozza, és az ablak az, ami ezt jelentéssé
    // teszi: „melyik kulcs állt aznap". Nyitott végű, 2020-tól érvényes sor egy
    // 2024-es számlára egy 2026-os kulcsot adna vissza.
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();

    foreach ($this->ownedTaxRates()->get() as $rate) {
        expect(substr((string) $rate->valid_from, 0, 10))->toBe('2026-01-01')
            ->and($rate->valid_to)->toBeNull();
    }
});

it('az észt kulcs 24% — 2025 júliusa óta', function () {
    // Konkrét szám, konkrét teszt. Az előző változat 22%-ot töltött be, ami
    // 2024-01-01 és 2025-06-30 között volt helyes; minden észt fogyasztónak
    // kiállított OSS-számla két százalékponttal kevesebbet vallott volna be.
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();

    expect($this->ownedTaxRates()->where('country', 'EE')->value('rate_bps'))->toBe(2_400);
});

it('a betöltés MINDEN VAGY SEMMI — félig telt tábla nincs', function () {
    // A feltevés-sértés korábban FAILURE-rel zárt, de a 27 sor már bent volt:
    // az üzemeltető azt látta, hogy a betöltés nem állt, közben minden bérlő
    // ÁFA-táblája megtelt.
    $this->loadTaxRate('AT', 'standard', 2_900);

    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertFailed();

    expect($this->ownedTaxRates()->count())->toBe(1);
});

it('egy LEZÁRT ablakú meglévő kulcsot is meglévőnek lát', function () {
    // Egy helyesbítő sor (DE 17%, 2026 végéig) teljesen szokványos. Az előző
    // változat csak a NYITOTT végű sorokat nézte, tehát ezt nem látta,
    // megpróbálta betölteni a sajátját, és nyers Postgres-kivétellel állt meg —
    // hat ország betöltése UTÁN, fél táblát hagyva.
    $this->loadTaxRate('DE', 'standard', 1_700, '2026-01-01', '2026-12-31');

    $this->artisan('ventpay:load-tax-rates', ['--force' => true])
        ->expectsOutputToContain('1 already on file')
        ->assertSuccessful();

    // A meglévő sor érintetlen, a többi huszonhat betöltve.
    expect($this->ownedTaxRates()->count())->toBe(27)
        ->and($this->ownedTaxRates()->where('country', 'DE')->count())->toBe(1)
        ->and($this->ownedTaxRates()->where('country', 'DE')->value('rate_bps'))->toBe(1_700);
});
