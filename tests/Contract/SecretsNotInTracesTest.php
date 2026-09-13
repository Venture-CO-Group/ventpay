<?php

declare(strict_types=1);

it('a kivétel-nyomkövetés nem viszi tovább a hívási argumentumokat', function () {
    // A `withToken()` a Bearer kulcsot egy fejléc-tömbben adja át a HTTP
    // kliensnek. Az a tömb a kivétel trace-ének egy frame-argumentuma lesz, és
    // bármely reporter, ami a trace argumentumait szerializálja, kiírja.
    //
    // Ezt viselkedéssel mérni nem lehet — a mai formázó `Array`-t ír, tehát
    // minden tiszta akkor is, ha a beállítás hiányzik. A beállítás megléte az,
    // ami mérhető.
    expect(ini_get('zend.exception_ignore_args'))->toBe('1');
});

it('a beállítás a konténerképben is ott van, nem csak futásidőben', function () {
    // Futásidőben állítva egy `ini_set` előtti fatal error trace-e még a régi
    // szabály szerint keletkezik. A kettő együtt fedi a teljes életciklust.
    $ini = (string) file_get_contents(base_path('docker/php/ventpay.ini'));

    expect($ini)->toContain('zend.exception_ignore_args = 1');
});
