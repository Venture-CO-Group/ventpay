<?php

declare(strict_types=1);

use App\Modules\Admin\Application\CsvWriter;

/**
 * A CSV-sor (UI v2 U5): a táblázatkezelő a `=`, `+`, `-`, `@` kezdetű cellát
 * képletként futtatja — a vevő által választott név ilyen cella.
 */
it('a képlet-kezdetű SZÖVEG cellát aposztróf védi', function (string $cell) {
    expect(CsvWriter::line([$cell]))->toBe("'{$cell}\r\n");
})->with(['=1+1', '+36301234567', '-2+3', '@SUM(A1)', "\t=1"]);

it('a kocsi-visszával kezdődő képlet is aposztrófot kap, és idézett marad', function () {
    expect(CsvWriter::line(["\r=1"]))->toBe("\"'\r=1\"\r\n");
});

it('a képlet-kezdetű szöveg, ha idézni is kell, idézőjelben marad, az aposztróffal', function () {
    expect(CsvWriter::line(['=HYPERLINK("http://x","y")']))->toBe("\"'=HYPERLINK(\"\"http://x\"\",\"\"y\"\")\"\r\n");
});

it('az egész szám NEM szöveg: a negatív minor-összeg szám marad', function () {
    expect(CsvWriter::line([-1500, 0, 42]))->toBe("-1500,0,42\r\n");
});

it('a többi cella változatlan, a vessző, idézőjel és sortörés idézett, a null üres, a bool szó', function () {
    expect(CsvWriter::line(['Kovács, Béla', 'a "b"', "két\nsor", null, true, false, 'sima']))
        ->toBe("\"Kovács, Béla\",\"a \"\"b\"\"\",\"két\nsor\",,true,false,sima\r\n");
});

it('a szöveg közepén álló képletjel nem kap aposztrófot', function () {
    expect(CsvWriter::line(['a=b', 'x-y', 'mail@example.test']))->toBe("a=b,x-y,mail@example.test\r\n");
});

it('lebegőpontos érték kivétellel elutasított — a fájlba sem kerülhet float', function () {
    // @phpstan-ignore-next-line a doc-típus a védelem; ez azt méri, hogy futásidőben is megáll.
    expect(fn () => CsvWriter::line([1.5]))->toThrow(LogicException::class)
        ->and(fn () => CsvWriter::line([2.0]))->toThrow(LogicException::class);
});
