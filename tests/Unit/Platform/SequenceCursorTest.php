<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Paging\SequenceCursor;

/**
 * A kurzor az append-only naplókhoz, amelyeknek saját sorszámuk van.
 *
 * Az audit-napló sorrendje a `sequence`, nem a `created_at`: egy kérés
 * minden sora ugyanazt az időbélyeget kapja, mert a `now()` a kérésre
 * befagy. A `(created_at, id)` kurzor ezért egy kérés írásait véletlen
 * sorrendben lapozná — pont azon a képernyőn, aminek az a dolga, hogy
 * megmondja, mi történt és milyen sorrendben.
 */
it('amit kódol, azt adja vissza', function () {
    expect(SequenceCursor::decode(SequenceCursor::at(12345)->encode())?->sequence)->toBe(12345);
});

it('a legnagyobb bigint is végigmegy', function () {
    expect(SequenceCursor::decode(SequenceCursor::at(PHP_INT_MAX)->encode())?->sequence)->toBe(PHP_INT_MAX);
});

it('létrehozáskor sem fogad el olyat, amit dekódoláskor elutasítana', function (int $sequence) {
    expect(fn () => SequenceCursor::at($sequence))->toThrow(InvalidArgumentException::class);
})->with(['nulla' => 0, 'negatív' => -1]);

it('az elrontott token NULL, soha nem kivétel', function (?string $token) {
    expect(SequenceCursor::decode($token))->toBeNull();
})->with([
    'nincs' => null,
    'üres' => '',
    'nem szám' => 'abc',
    'nulla' => '0',
    'negatív' => '-5',
    'vezető nulla' => '007',
    'tizedes' => '1.5',
    'exponens' => '1e5',
    'szóköz' => ' 5',
    'záró újsor' => "5\n",
    'hexa' => '0x1A',
    'bigint fölött' => '9223372036854775808',
    'nagyon hosszú' => str_repeat('9', 400),
    'plusz jel' => '+5',
]);
