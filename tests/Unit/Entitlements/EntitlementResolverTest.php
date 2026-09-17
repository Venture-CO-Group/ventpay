<?php

declare(strict_types=1);

use App\Modules\Entitlements\Domain\EntitlementAccess;
use App\Modules\Entitlements\Domain\EntitlementResolver;
use App\Modules\Entitlements\Domain\SubscriptionFacts;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;

/**
 * Specifikáció 15.2–15.3: mit használhat az ügyfél, és meddig.
 *
 * A lépcső fokozatossága itt válik láthatóvá a fogyasztó app számára: a
 * `past_due` még TELJES hozzáférés (csak egy banner), az `unpaid` már csak
 * olvasás, a `canceled` visszavonva. A sorrend nem kedvesség — az azonnal
 * kizárt ügyfél nem jön vissza.
 */
function facts(SubscriptionState $state, array $features = [], ?Carbon $until = null): SubscriptionFacts
{
    return new SubscriptionFacts(
        subscriptionId: 'sub-1',
        planKey: 'pro',
        state: $state,
        features: $features,
        currentPeriodEnd: $until ?? Carbon::parse('2026-10-09T00:00:00Z'),
    );
}

it('az aktív előfizetés TELJES hozzáférést ad', function () {
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::Active)]);

    expect($snapshot->access)->toBe(EntitlementAccess::Full)
        ->and($snapshot->status)->toBe('active')
        ->and($snapshot->plan)->toBe('pro');
});

it('a próbaidős is teljes hozzáférést kap', function () {
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::Trialing)])->access)
        ->toBe(EntitlementAccess::Full);
});

it('a KÉSEDELMES még teljes hozzáférést kap — csak egy banner jár hozzá', function () {
    // A hetedik napig a spec szerint teljes a hozzáférés. Aki az első
    // sikertelen terhelésnél kizárja az ügyfelet, az olyan vevőt veszít el, aki
    // csak elfelejtette frissíteni a kártyáját.
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::PastDue)])->access)
        ->toBe(EntitlementAccess::Full);
});

it('a FIZETETLEN csak olvasás — az adat elérhető, az írás tiltva', function () {
    // Nem kizárás: az ügyfél adata az ÖVÉ, és egy fizetési vita nem ok arra,
    // hogy ne férjen hozzá.
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::Unpaid)])->access)
        ->toBe(EntitlementAccess::ReadOnly);
});

it('a szüneteltetett is csak olvasás', function () {
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::Paused)])->access)
        ->toBe(EntitlementAccess::ReadOnly);
});

it('a LEMONDOTT visszavonva', function () {
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::Canceled)])->access)
        ->toBe(EntitlementAccess::Revoked);
});

it('előfizetés nélkül nincs jogosultság — de van válasz', function () {
    // Nem 404: a kérdés értelmes, a válasz az, hogy semmit. Egy hibakód a
    // fogyasztó appot arra kényszerítené, hogy a hiányt hibaként kezelje, és
    // egy kimaradástól nem tudná megkülönböztetni.
    $snapshot = (new EntitlementResolver)->resolve('cus-1', []);

    expect($snapshot->access)->toBe(EntitlementAccess::Revoked)
        ->and($snapshot->plan)->toBeNull()
        ->and($snapshot->features)->toBe([]);
});

it('a jogosultságokat a PLAN adja, nem külön tábla', function () {
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [
        facts(SubscriptionState::Active, ['projects' => 50, 'storage_gb' => 100, 'ai_credits' => null]),
    ]);

    // A null korlátlan, nem nulla: nulla kvótával a funkció egyáltalán nem
    // használható, ami az ellenkező állítás.
    //
    // A sorrend rendezett, mert az etag ezen áll — a fogyasztó app különben
    // minden kérésnél frissítene, és a valódi változás elveszne a zajban.
    expect($snapshot->features)->toBe(['ai_credits' => null, 'projects' => 50, 'storage_gb' => 100]);
});

it('a VISSZAVONT jogosultság semmit nem sorol fel', function () {
    // „Visszavonva, ötven projekt" — az első fogyasztó, aki a funkciókat nézi
    // a hozzáférés ellenőrzése nélkül, megadja őket. És nem is téved: a kettőt
    // egyezőnek várni jogos.
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [
        facts(SubscriptionState::Canceled, ['projects' => 50]),
    ]);

    expect($snapshot->features)->toBe([]);
});

it('több előfizetésnél a TÖBBET adó dönt', function () {
    // Egy ügyfélnek lehet egy lemondott és egy aktív előfizetése. A kizárás
    // nem lehet a véletlen sorrend kérdése.
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [
        facts(SubscriptionState::Canceled, ['projects' => 1]),
        facts(SubscriptionState::Active, ['projects' => 50]),
    ]);

    expect($snapshot->access)->toBe(EntitlementAccess::Full)
        ->and($snapshot->features)->toBe(['projects' => 50]);
});

it('azonos hozzáférésnél a KÉSŐBB lejáró dönt', function () {
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [
        facts(SubscriptionState::Active, ['projects' => 10], Carbon::parse('2026-07-01T00:00:00Z')),
        facts(SubscriptionState::Active, ['projects' => 50], Carbon::parse('2026-10-09T00:00:00Z')),
    ]);

    expect($snapshot->features)->toBe(['projects' => 50])
        ->and($snapshot->validUntil?->toIso8601String())->toBe('2026-10-09T00:00:00+00:00');
});

it('az ETag ugyanarra a tartalomra UGYANAZ', function () {
    // Ezen áll a fogyasztó app gyorsítótára: ha az etag stabil, a változás
    // valódi jelzés, nem zaj.
    $resolver = new EntitlementResolver;

    $first = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['projects' => 50])]);
    $second = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['projects' => 50])]);

    expect($first->etag)->toBe($second->etag);
});

it('és MÁS tartalomra más', function () {
    $resolver = new EntitlementResolver;

    $full = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['projects' => 50])]);
    $fewer = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['projects' => 10])]);
    $readOnly = $resolver->resolve('cus-1', [facts(SubscriptionState::Unpaid, ['projects' => 50])]);

    expect($full->etag)->not->toBe($fewer->etag)
        ->and($full->etag)->not->toBe($readOnly->etag);
});

it('az ETag nem függ a jogosultságok SORRENDJÉTŐL', function () {
    // Két lekérdezés ugyanazt a tartalmat más sorrendben adhatja vissza. Ha az
    // etag ettől változna, a fogyasztó app minden kérésnél frissítene — és a
    // valódi változás elveszne a zajban.
    $resolver = new EntitlementResolver;

    $first = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['a' => 1, 'b' => 2])]);
    $second = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, ['b' => 2, 'a' => 1])]);

    expect($first->etag)->toBe($second->etag);
});

it('minden állapothoz a MEGNEVEZETT hozzáférés tartozik', function (string $state, string $access) {
    // A korábbi változat vákuumban volt igaz: egy enumot visszaadó `match`-re
    // a „kapott valamit" állítás mindig teljesül. A review mutánsa ezt ki is
    // használta — `incomplete` és `incomplete_expired` TELJES hozzáférésre
    // állítva a 2127 tesztes készlet zöld maradt, vagyis a regisztrált, de
    // soha nem fizető ügyfél megkapta volna a fizetős terméket.
    expect((new EntitlementResolver)->resolve('cus-1', [facts(SubscriptionState::from($state))])->access->value)
        ->toBe($access);
})->with([
    ['active', 'full'],
    ['trialing', 'full'],
    ['past_due', 'full'],
    ['unpaid', 'read_only'],
    ['paused', 'read_only'],
    ['canceled', 'revoked'],
    // A frissen létrehozott előfizetés állapota: fizetés nélkül nincs termék.
    ['incomplete', 'revoked'],
    ['incomplete_expired', 'revoked'],
]);

it('és a felsorolás LEFEDI az összes állapotot', function () {
    // Enélkül egy új állapot úgy kerülne be, hogy a fenti táblázat nem tud
    // róla — és a hiánya nem bukna el sehol.
    $covered = ['active', 'trialing', 'past_due', 'unpaid', 'paused', 'canceled', 'incomplete', 'incomplete_expired'];

    expect(array_map(fn (SubscriptionState $s): string => $s->value, SubscriptionState::cases()))
        ->toEqualCanonicalizing($covered);
});

it('az ETag a PLAN-tól is függ', function () {
    // Azonos funkciókészletű plan-váltás (`pro` → `pro-eu`) is változás: a
    // fogyasztó app a plan nevét mutatja a felhasználónak.
    $resolver = new EntitlementResolver;

    $pro = $resolver->resolve('cus-1', [facts(SubscriptionState::Active)]);
    $other = $resolver->resolve('cus-1', [new SubscriptionFacts('sub-1', 'pro-eu', SubscriptionState::Active, [], Carbon::parse('2026-10-09T00:00:00Z'))]);

    expect($pro->etag)->not->toBe($other->etag);
});

it('és az ÉRVÉNYESSÉG végétől is', function () {
    // A periódus megújulása változás: a fogyasztó app eddig cache-el.
    $resolver = new EntitlementResolver;

    $october = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, [], Carbon::parse('2026-10-09T00:00:00Z'))]);
    $november = $resolver->resolve('cus-1', [facts(SubscriptionState::Active, [], Carbon::parse('2026-11-09T00:00:00Z'))]);

    expect($october->etag)->not->toBe($november->etag);
});

it('a FIZETŐ előfizetés megelőzi a próbaidőst', function () {
    // Egy próbaidős enterprise csomag különben legyőzné az aktív pro-t, és a
    // nagyobb funkciókészletet adná ki — a próbaidő végével mint
    // `valid_until`, amiig a fogyasztó app cache-el.
    $snapshot = (new EntitlementResolver)->resolve('cus-1', [
        new SubscriptionFacts('sub-a', 'pro', SubscriptionState::Active, ['projects' => 50], Carbon::parse('2026-10-01T00:00:00Z')),
        new SubscriptionFacts('sub-b', 'enterprise', SubscriptionState::Trialing, ['projects' => 500], Carbon::parse('2026-12-01T00:00:00Z')),
    ]);

    expect($snapshot->plan)->toBe('pro')
        ->and($snapshot->features)->toBe(['projects' => 50]);
});

it('teljesen azonos rangú előfizetéseknél a válasz STABIL', function () {
    // Két aktív előfizetés azonos periódusvéggel: a válasz nem függhet attól,
    // melyiket érte el előbb a lekérdezés.
    $a = new SubscriptionFacts('sub-a', 'starter', SubscriptionState::Active, ['projects' => 3], Carbon::parse('2026-10-01T00:00:00Z'));
    $b = new SubscriptionFacts('sub-b', 'pro', SubscriptionState::Active, ['projects' => 50], Carbon::parse('2026-10-01T00:00:00Z'));

    $resolver = new EntitlementResolver;

    expect($resolver->resolve('cus-1', [$a, $b])->plan)
        ->toBe($resolver->resolve('cus-1', [$b, $a])->plan);
});
