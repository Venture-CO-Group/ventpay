<?php

declare(strict_types=1);

use App\Support\Logging\SanitizedFailureText;

/**
 * HUMAN-QUEUE #81 (a): the wrapper's whole job is that `(string) $wrapper`
 * is EXACTLY the reduced text — not the base `Exception::__toString()`
 * dump, which would reintroduce a class name and a stack trace nobody asked
 * for in place of the one that was reduced away.
 */
it('a string-re alakítás pontosan a csökkentett szöveget adja, nem a kivétel alap dumpját', function () {
    $wrapped = new SanitizedFailureText('App\\Modules\\...\\QueryException (SQLSTATE 23505)');

    expect((string) $wrapped)->toBe('App\\Modules\\...\\QueryException (SQLSTATE 23505)')
        ->and((string) $wrapped)->not->toContain('Stack trace')
        ->and((string) $wrapped)->not->toContain(__FILE__);
});

it('Throwable és Exception is — mindkét szolgáltatói felület deklarált típusát kielégíti', function () {
    $wrapped = new SanitizedFailureText('x');

    expect($wrapped)->toBeInstanceOf(Throwable::class)
        ->and($wrapped)->toBeInstanceOf(Exception::class);
});
