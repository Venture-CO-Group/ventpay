<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A kurzor, amit minden admin lista használ — egyszer megírva.
 *
 * Az előfizetés-listán három biztonsági review kör kellett, mire a dekódoló
 * helyes lett, és a második és harmadik kör a SAJÁT javításaimat találta
 * hiányosnak. Kilenc további listát ugyanerre a mintára építeni kilenc
 * esélyt adna ugyanarra a hibára. Ezért a kódoló itt él, a `Platform\Domain`
 * rétegben, amit minden modul keresztezhet, és a listák csak használják.
 *
 * Ezek a tesztek adatbázis nélkül futnak. Hogy a Postgres minden elfogadott
 * határt el is fogad, azt az előfizetés-lista HTTP-szintű tesztje méri.
 */
const A_UUID = '0192f4a0-0000-7000-8000-000000000001';

it('amit kódol, azt pontosan visszaadja — mikroszekundumra', function () {
    $moment = Carbon::parse('2026-09-23 10:11:12.345678', 'UTC');

    $decoded = KeysetCursor::decode(KeysetCursor::at($moment, A_UUID)->encode());

    expect($decoded)->not->toBeNull()
        ->and($decoded->after->format('Y-m-d H:i:s.u'))->toBe('2026-09-23 10:11:12.345678')
        ->and($decoded->id)->toBe(A_UUID);
});

it('a token URL-biztos ábécében van, kitöltés nélkül', function () {
    // A sima base64 `+`-ja egy query stringben szóközzé dekódolódik.
    for ($i = 0; $i < 200; $i++) {
        $token = KeysetCursor::at(Carbon::now()->addMicroseconds(random_int(0, 10 ** 9)), (string) Str::uuid7())->encode();

        expect($token)->toMatch('/^[A-Za-z0-9_-]+$/');
    }
});

it('nem-UTC pillanatot UTC-ben kódol, ugyanarra az időpontra', function () {
    $budapest = Carbon::parse('2026-09-23 12:00:00.000001', 'Europe/Budapest');

    $boundary = KeysetCursor::decode(KeysetCursor::at($budapest, A_UUID)->encode())->boundary();

    expect($boundary[0])->toBe('2026-09-23T10:00:00.000001+00:00');
});

it('létrehozáskor sem fogad el olyat, amit dekódoláskor elutasítana', function (Carbon $moment, string $id) {
    // Egy kódoló, ami olyan tokent ad ki, amit a saját dekódolója eldob,
    // csendben az első lapra küldi az olvasót — ugyanaz a hiba, csak
    // belülről.
    expect(fn () => KeysetCursor::at($moment, $id))->toThrow(InvalidArgumentException::class);
})->with([
    'nem uuid' => [Carbon::parse('2026-01-01', 'UTC'), 'nem-uuid'],
    '1970 előtti' => [Carbon::parse('1969-12-31 23:59:59', 'UTC'), A_UUID],
    '9999 utáni' => [Carbon::create(10000, 1, 1, 0, 0, 0, 'UTC'), A_UUID],
]);

it('a határ MINDIG a saját kanonikus alakunk', function () {
    $boundary = KeysetCursor::at(Carbon::parse('2026-01-01 00:00:00', 'UTC'), A_UUID)->boundary();

    expect($boundary)->toBe(['2026-01-01T00:00:00.000000+00:00', A_UUID]);
});

it('az elrontott token NULL, soha nem kivétel', function (?string $token) {
    expect(KeysetCursor::decode($token))->toBeNull();
})->with([
    'nincs token' => null,
    'üres' => '',
    'nem base64' => 'ez-nem-kurzor!',
    'base64, se időbélyeg se uuid' => base64_encode('foo|bar'),
    'jó időbélyeg, rossz uuid' => base64_encode('2026-01-01T00:00:00.000000+00:00|nem-uuid'),
    'pipe nélkül' => base64_encode('nincs elvalaszto'),
    'hosszabb a plafonnál' => str_repeat('A', 300),
    'relatív időpont' => base64_encode('now|'.A_UUID),
    'holnap' => base64_encode('tomorrow|'.A_UUID),
    'epoch jelölés' => base64_encode('@0|'.A_UUID),
    'üres időbélyeg' => base64_encode('|'.A_UUID),
    'relatív kifejezés' => base64_encode('first day of next month|'.A_UUID),
    'időköz' => base64_encode('+1 week|'.A_UUID),
    'újsor a kötésben' => base64_encode("2026-01-01T00:00:00.000000+00:00\nhamis sor|".A_UUID),
    'nulladik év' => base64_encode('0000-01-01T00:00:00.000000+00:00|'.A_UUID),
    'képtelen eltolás' => base64_encode('2026-01-01T00:00:00.000000+99:00|'.A_UUID),
    'határon túli eltolás' => base64_encode('2026-01-01T00:00:00.000000+16:00|'.A_UUID),
    'valós, de nem UTC eltolás' => base64_encode('2026-01-01T00:00:00.000000+01:00|'.A_UUID),
    'szökőmásodperc' => base64_encode('2026-12-31T23:59:60.000000+00:00|'.A_UUID),
    'nem szökőév febr. 29' => base64_encode('2025-02-29T00:00:00.000000+00:00|'.A_UUID),
    'hét jegyű mikroszekundum' => base64_encode('2026-01-01T00:00:00.0000001+00:00|'.A_UUID),
    'uuid után még egy pipe' => base64_encode('2026-01-01T00:00:00.000000+00:00|'.A_UUID.'|x'),
    'Postgres saját alakja' => base64_encode('2026-01-01 00:00:00.000000+00|'.A_UUID),
]);

it('FUZZ: semmilyen mutáció nem dob, és ami átmegy, az kanonikus', function () {
    // A harmadik review kör 250 000 bemenettel mérte ezt egyszer. Itt
    // minden futáskor lefut egy kisebb adag — egy egyszer lefuttatott fuzz
    // a következő refaktorálásnál már nem véd semmit.
    $valid = KeysetCursor::at(Carbon::parse('2026-09-23 10:11:12.345678', 'UTC'), A_UUID)->encode();
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_+/=| ';
    mt_srand(20260923);

    for ($i = 0; $i < 5000; $i++) {
        $token = $valid;
        $edits = mt_rand(1, 4);

        for ($e = 0; $e < $edits; $e++) {
            $pos = mt_rand(0, strlen($token) - 1);
            $token = substr_replace($token, $alphabet[mt_rand(0, strlen($alphabet) - 1)], $pos, mt_rand(0, 1));
        }

        $decoded = KeysetCursor::decode($token);

        if ($decoded !== null) {
            [$moment, $id] = $decoded->boundary();

            expect($moment)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/')
                ->and((int) substr($moment, 0, 4))->toBeGreaterThanOrEqual(1970)
                ->and(Str::isUuid($id))->toBeTrue();
        }
    }
});
