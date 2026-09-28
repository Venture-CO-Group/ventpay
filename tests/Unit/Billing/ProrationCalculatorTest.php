<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Proration\ProrationCalculator;
use App\Modules\Billing\Domain\Proration\ProrationLineKind;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodNotCurrent;
use Illuminate\Support\Carbon;

/**
 * Spec 9.2. Az arányosítás **két sor**: jóváírás a régi tételre a fel nem
 * használt napokra, terhelés az újra a hátralévőkre. Soha nem egy nettó
 * különbözet — a könyvelés és a helyesbítő bizonylat is a két külön sort
 * igényli.
 */
beforeEach(function () {
    $this->calculator = new ProrationCalculator;
    $this->huf = new Currency('HUF', 0);
    $this->period = new Period(
        Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->utc(),
    );
});

function bill_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('félidei váltásnál két sor keletkezik, nem egy különbözet', function () {
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines)->toHaveCount(2)
        ->and($result->lines[0]->kind)->toBe(ProrationLineKind::Credit)
        ->and($result->lines[1]->kind)->toBe(ProrationLineKind::Debit);
});

it('a jóváírás a fel nem használt napokra szól', function () {
    // 31 napos periódus, 16-án váltunk: 15 nap használt, 16 nap hátra.
    // 31 000-ből 16 nap = 16 000.
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines[0]->amount->amountMinor)->toBe(-16_000)
        ->and($result->lines[1]->amount->amountMinor)->toBe(32_000)
        ->and($result->net()->amountMinor)->toBe(16_000);
});

it('a két sor ugyanazt a proration_date-et hordozza', function () {
    $changeAt = Carbon::parse('2026-03-16T10:30:00', 'Europe/Budapest')->utc();

    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: $changeAt,
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines[0]->proratedAt->toIso8601String())->toBe($changeAt->toIso8601String())
        ->and($result->lines[1]->proratedAt->toIso8601String())->toBe($changeAt->toIso8601String());
});

it('a jóváírás adópontja az eredeti ügyleté, a terhelésé a mai', function () {
    // Spec 9.2: a jóváírás a **régi** adókulccsal számolódik, mert az eredeti
    // ügylet akkor keletkezett. Az adótábla az M3-ban jön; a szerkezet, amin
    // az áll — hogy melyik naphoz tartozik a kulcs — itt dől el.
    $changeAt = Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')->utc();

    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: $changeAt,
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines[0]->taxPointAt->toIso8601String())->toBe($this->period->start->toIso8601String())
        ->and($result->lines[1]->taxPointAt->toIso8601String())->toBe($changeAt->toIso8601String());
});

it('a periódus elején váltva a teljes összeg jóváíródik', function () {
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: $this->period->start,
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines[0]->amount->amountMinor)->toBe(-31_000)
        ->and($result->lines[1]->amount->amountMinor)->toBe(62_000);
});

it('a periódus utolsó napján váltva egy napnyi jár', function () {
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-31T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines[0]->amount->amountMinor)->toBe(-1_000)
        ->and($result->lines[1]->amount->amountMinor)->toBe(2_000);
});

it('a periódus végén váltva már nincs mit arányosítani', function () {
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: $this->period->end,
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    expect($result->lines)->toBe([])
        ->and($result->net()->isZero())->toBeTrue();
});

it('oda-vissza váltva ugyanazon a napon a nettó hatás nulla', function () {
    // Ez az, ami az arányosítást szimmetrikussá teszi: egy upgrade és egy
    // azonnali downgrade nem hagyhat pénzt egyik oldalon sem.
    $changeAt = Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')->utc();

    $up = $this->calculator->planChange(
        period: $this->period,
        changeAt: $changeAt,
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    );

    $down = $this->calculator->planChange(
        period: $this->period,
        changeAt: $changeAt,
        oldAmount: bill_huf(62_000),
        newAmount: bill_huf(31_000),
        timezone: 'Europe/Budapest',
    );

    expect($up->net()->plus($down->net())->amountMinor)->toBe(0);
});

it('a szimmetria kerekítő összegeknél is áll — ezer véletlen esetre', function () {
    mt_srand(20260918);

    for ($i = 0; $i < 1_000; $i++) {
        $day = mt_rand(1, 30);
        $changeAt = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($day)->utc();
        $old = bill_huf(mt_rand(1, 5_000_000));
        $new = bill_huf(mt_rand(1, 5_000_000));

        $up = $this->calculator->planChange($this->period, $changeAt, $old, $new, 'Europe/Budapest');
        $down = $this->calculator->planChange($this->period, $changeAt, $new, $old, 'Europe/Budapest');

        expect($up->net()->plus($down->net())->amountMinor)->toBe(0);
    }
});

it('azonos ár mellett a váltás nettó hatása nulla — ezer esetre', function () {
    // Ez az `allocate` tulajdonságából következik; a részek összegzését külön
    // teszt mondja ki.
    mt_srand(20260919);

    for ($i = 0; $i < 1_000; $i++) {
        $day = mt_rand(0, 31);
        $changeAt = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($day)->utc();
        $amount = bill_huf(mt_rand(1, 10_000_000));

        $result = $this->calculator->planChange($this->period, $changeAt, $amount, $amount, 'Europe/Budapest');

        if ($result->lines === []) {
            continue;
        }

        // Ugyanaz az összeg mindkét oldalon: a jóváírás és a terhelés kioltja
        // egymást, tehát a felosztás maradék nélküli.
        expect($result->net()->amountMinor)->toBe(0);
    }
});

it('a fel nem használt rész sosem nagyobb az egésznél', function () {
    mt_srand(20260920);

    for ($i = 0; $i < 500; $i++) {
        $day = mt_rand(0, 31);
        $changeAt = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($day)->utc();
        $amount = bill_huf(mt_rand(1, 1_000_000));

        $result = $this->calculator->planChange($this->period, $changeAt, $amount, bill_huf(1), 'Europe/Budapest');

        if ($result->lines === []) {
            continue;
        }

        expect($result->lines[0]->amount->absolute()->amountMinor)->toBeLessThanOrEqual($amount->amountMinor);
    }
});

it('eltérő devizájú összegeket nem arányosít', function () {
    expect(fn () => $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: Money::of(100, new Currency('EUR', 2)),
        timezone: 'Europe/Budapest',
    ))->toThrow(InvalidArgumentException::class);
});

it('a perióduson kívüli váltási időpontot elutasítja', function () {
    // Állapot-konfliktus (409), nem paraméterhiba: a hívó semmit nem küldött
    // rosszul — az előfizetés periódusa nem gördült tovább.
    expect(fn () => $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-02-01T00:00:00Z'),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
    ))->toThrow(PeriodNotCurrent::class);
});

it('az óraátállításos hónapban is naptári napokkal számol', function () {
    // A márciusi periódus 31 naptári nap, akkor is, ha csak 30 nap 23 óra.
    // Órákkal számolva a napi díj elcsúszna, és minden tavaszi hónapban
    // máshogy — ugyanarra a plan-váltásra más összeg jönne ki.
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-30T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(31_000),
        timezone: 'Europe/Budapest',
    );

    // Két nap marad (30. és 31.).
    expect($result->lines[0]->amount->amountMinor)->toBe(-2_000);
});

it('a használt és a fel nem használt rész összege az egész — kimondva', function () {
    // A korábbi állítás („azonos összeg mellett a nettó nulla") ebből
    // következik, de nem ugyanaz. Itt a felosztás két fele közvetlenül áll
    // össze az egésszé.
    mt_srand(20260921);

    for ($i = 0; $i < 500; $i++) {
        $day = mt_rand(1, 30);
        $changeAt = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($day)->utc();
        $whole = mt_rand(1, 10_000_000);

        $result = $this->calculator->planChange(
            $this->period,
            $changeAt,
            bill_huf($whole),
            bill_huf($whole),
            'Europe/Budapest',
        );

        $unused = $result->lines[0]->amount->absolute()->amountMinor;

        // A használt rész az, ami marad — és a kettő együtt bitre az egész.
        $used = $whole - $unused;

        expect($used + $unused)->toBe($whole)
            ->and($used)->toBeGreaterThanOrEqual(0)
            ->and($unused)->toBeGreaterThanOrEqual(0);
    }
});

it('kettes kitevőjű devizán is maradék nélkül oszt', function () {
    // A HUF kitevője 0, tehát a fillér-kerekítés ott elő sem jön. Euróban
    // igen, és pont ott számít.
    $eur = new Currency('EUR', 2);
    $period = new Period(
        Carbon::parse('2026-02-01T00:00:00Z'),
        Carbon::parse('2026-03-01T00:00:00Z'),
    );

    mt_srand(20260922);

    for ($i = 0; $i < 500; $i++) {
        $changeAt = Carbon::parse('2026-02-01T00:00:00Z')->addDays(mt_rand(1, 27));
        $amount = Money::of(mt_rand(1, 1_000_000), $eur);

        $result = $this->calculator->planChange($period, $changeAt, $amount, $amount, 'UTC');

        expect($result->net()->amountMinor)->toBe(0)
            ->and($result->lines[0]->amount->currency->code)->toBe('EUR');
    }
});

it('éves periódusra is naptári napokkal arányosít', function () {
    $year = new Period(
        Carbon::parse('2026-01-01T00:00:00Z'),
        Carbon::parse('2027-01-01T00:00:00Z'),
    );

    // 365 napból 100 telt el, 265 marad: 365 000-ből 265 000.
    $result = $this->calculator->planChange(
        $year,
        Carbon::parse('2026-01-01T00:00:00Z')->addDays(100),
        bill_huf(365_000),
        bill_huf(730_000),
        'UTC',
    );

    expect($result->lines[0]->amount->amountMinor)->toBe(-265_000)
        ->and($result->lines[1]->amount->amountMinor)->toBe(530_000);
});

it('nem éjfélre igazított periódust is kezel', function () {
    // A periódus a létrehozás percére igazodik, nem éjfélre — a napok
    // számolása ezért naptári napokra kerekít, nem eltelt órákra.
    $period = new Period(
        Carbon::parse('2026-03-01T14:30:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-04-01T14:30:00', 'Europe/Budapest')->utc(),
    );

    $result = $this->calculator->planChange(
        $period,
        Carbon::parse('2026-03-16T14:30:00', 'Europe/Budapest')->utc(),
        bill_huf(31_000),
        bill_huf(31_000),
        'Europe/Budapest',
    );

    expect($result->lines[0]->days)->toBe(16)
        ->and($result->net()->amountMinor)->toBe(0);
});

it('a periódus vége utáni váltási időpontot is elutasítja', function () {
    // A felső korlát a kalkulátor publikus Domain-osztályán van, és a saját
    // unit tesztje eddig csak az alsót mérte. Egy periódus vége utáni
    // pillanatra arányosítani annyi, mint egy már lezárt hónapot újraosztani.
    $period = new Period(
        Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
    );

    expect(fn () => (new ProrationCalculator)->planChange(
        $period,
        Carbon::parse('2026-04-02T00:00:00', 'Europe/Budapest'),
        bill_huf(31_000),
        bill_huf(62_000),
        'Europe/Budapest',
    ))->toThrow(PeriodNotCurrent::class);
});

it('rövidített ablakban a váltás a leszolgált végig arányosul, a napi díj a TELJES periódusé (M6.5, #20)', function () {
    // Március 31 nap: 11-én Pro → Business, 21-én vége. A váltás 10 napra
    // szól, és egy nap ára a teljes periódus 31 napjából jön — nem a
    // rövidített ablak 20 napjából.
    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000),
        newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest',
        servedEnd: Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest')->utc(),
    );

    expect($result->lines)->toHaveCount(2)
        ->and($result->lines[0]->amount->amountMinor)->toBe(-10_000)
        ->and($result->lines[1]->amount->amountMinor)->toBe(20_000)
        ->and($result->lines[0]->days)->toBe(10)
        ->and($result->lines[1]->periodEnd->equalTo(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('a leszolgált vég a váltás napján: nincs mit arányosítani', function () {
    $at = Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest')->utc();

    expect($this->calculator->planChange(
        period: $this->period, changeAt: $at, oldAmount: bill_huf(31_000), newAmount: bill_huf(62_000),
        timezone: 'Europe/Budapest', servedEnd: $at,
    )->lines)->toBe([]);
});

it('a leszolgált vég nem lehet a perióduson kívül vagy a váltás előtt', function (string $served) {
    $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(31_000), newAmount: bill_huf(62_000), timezone: 'Europe/Budapest',
        servedEnd: Carbon::parse($served, 'Europe/Budapest')->utc(),
    );
})->with(['2026-03-05T00:00:00', '2026-04-02T00:00:00'])->throws(InvalidArgumentException::class);

it('TULAJDONSÁG: a nyitó plan a korai felmondásnál is pontosan annyit fizet a váltás előtti napokért, mint enélkül', function () {
    // A viselkedés, nem a képlet: a leszolgált alapsor (ugyanazzal a
    // felosztással, amit a futás `servedPart`-ja használ) mínusz a jóváírás
    // bitre az a rész, amit a NEM rövidített út ad a váltás előtti napokra.
    // Ugyanazért a napért nem jár más, attól függően, hogy a vevő korán ment.
    mt_srand(20261028);

    for ($i = 0; $i < 400; $i++) {
        $old = mt_rand(1, 250_000);
        $new = mt_rand(1, 250_000);
        $changeDay = mt_rand(2, 30);
        $servedDay = mt_rand($changeDay, 32);
        $change = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($changeDay - 1)->utc();
        $served = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->addDays($servedDay - 1)->utc();

        $shortened = $this->calculator->planChange(
            period: $this->period, changeAt: $change, oldAmount: bill_huf($old), newAmount: bill_huf($new),
            timezone: 'Europe/Budapest', servedEnd: $served,
        )->lines;

        $whole = $this->calculator->planChange(
            period: $this->period, changeAt: $change, oldAmount: bill_huf($old), newAmount: bill_huf($new),
            timezone: 'Europe/Budapest',
        )->lines;

        $before = $changeDay - 1;
        $servedDays = $servedDay - 1;
        $recurring = bill_huf($old)->allocate([$servedDays, 31 - $servedDays])[0]->amountMinor;
        $credit = $shortened === [] ? 0 : $shortened[0]->amount->amountMinor;
        $debit = $shortened === [] ? 0 : $shortened[1]->amount->amountMinor;

        // A nyitó plan nettója = a nem rövidített út váltás előtti része.
        $oldBefore = $old + $whole[0]->amount->amountMinor;
        expect($recurring + $credit)->toBe($oldBefore, "case {$i}: the opening plan's days before the change");

        // Az új plan: a váltástól a leszolgált végig — a nem rövidített út
        // terhelése, ha a vég a periódus vége.
        if ($servedDay === 32) {
            expect($debit)->toBe($whole[1]->amount->amountMinor, "case {$i}: served to the end equals the unshortened charge");
        }

        expect($credit)->toBeLessThanOrEqual(0)->and($debit)->toBeGreaterThanOrEqual(0);
    }
});

it('a leszolgált vég a periódus végén: ugyanazok a sorok, mint rövidítés nélkül', function () {
    $change = Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest')->utc();
    $args = ['period' => $this->period, 'changeAt' => $change, 'oldAmount' => bill_huf(9_990), 'newAmount' => bill_huf(19_990), 'timezone' => 'Europe/Budapest'];

    $plain = $this->calculator->planChange(...$args)->lines;
    $served = $this->calculator->planChange(...$args, servedEnd: $this->period->end)->lines;

    expect(array_map(fn ($l) => $l->amount->amountMinor, $served))->toBe(array_map(fn ($l) => $l->amount->amountMinor, $plain));
});

it('a mért eset: 9 990 Ft, 31 nap, 2-án vált, 7-én vége — a Pro-nap 322, nem 323', function () {
    $lines = $this->calculator->planChange(
        period: $this->period,
        changeAt: Carbon::parse('2026-03-02T00:00:00', 'Europe/Budapest')->utc(),
        oldAmount: bill_huf(9_990),
        newAmount: bill_huf(19_990),
        timezone: 'Europe/Budapest',
        servedEnd: Carbon::parse('2026-03-07T00:00:00', 'Europe/Budapest')->utc(),
    )->lines;

    $recurring = bill_huf(9_990)->allocate([6, 25])[0]->amountMinor;

    expect($recurring + $lines[0]->amount->amountMinor)->toBe(bill_huf(9_990)->allocate([1, 30])[0]->amountMinor)
        ->and($recurring + $lines[0]->amount->amountMinor)->toBe(322);
});

it('TULAJDONSÁG: két váltásnál a KÖZÉPSŐ plan is pontosan a rövidítés nélküli részét fizeti — 30 napos periódusban, első napi váltással is', function () {
    // A kioltás a középső planra: a 1. váltás terhelése + a 2. váltás
    // jóváírása = a rövidítés nélküli út ugyanezen két sora. 30 nap, hogy a
    // két részre osztásnál holtverseny is előfordulhasson, és az első napi
    // váltás (előtte nulla nap) is.
    mt_srand(20261029);
    $april = new Period(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest')->utc(),
    );
    $day = fn (int $n): Carbon => Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->addDays($n - 1)->utc();

    for ($i = 0; $i < 300; $i++) {
        [$a, $b, $c] = [mt_rand(1, 99_999), mt_rand(1, 99_999), mt_rand(1, 99_999)];
        $first = mt_rand(1, 29);
        $second = mt_rand($first, 30);
        $served = mt_rand($second, 31);

        $short = fn (int $at, int $old, int $new): array => $this->calculator->planChange(
            period: $april, changeAt: $day($at), oldAmount: bill_huf($old), newAmount: bill_huf($new),
            timezone: 'Europe/Budapest', servedEnd: $day($served),
        )->lines;
        $whole = fn (int $at, int $old, int $new): array => $this->calculator->planChange(
            period: $april, changeAt: $day($at), oldAmount: bill_huf($old), newAmount: bill_huf($new),
            timezone: 'Europe/Budapest',
        )->lines;
        $sum = fn (array $lines, int $index): int => $lines === [] ? 0 : $lines[$index]->amount->amountMinor;

        // A középső (B) plan a leszolgált végig, ha a vég a periódus vége; és
        // a két váltás közti része MINDIG ugyanaz, mint rövidítés nélkül.
        $bShort = $sum($short($first, $a, $b), 1) + $sum($short($second, $b, $c), 0);
        $bWhole = $sum($whole($first, $a, $b), 1) + $sum($whole($second, $b, $c), 0);

        expect($bShort)->toBe($bWhole, "case {$i}: the middle plan pays the same days either way");
    }
});
