<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Secrets\Secret;

/*
 * M7.8a (ADR 0014): the value object every connector secret travels in. It is
 * built so the usual leaks — a cast, a dump, a log context, json_encode, a
 * queue payload, a stack trace — show the secret nowhere.
 */
const SECRET_CANARY = 'canary-not-a-real-key-ventpay-secret-test';

it('gives the value back only through reveal()', function () {
    expect((new Secret(SECRET_CANARY))->reveal())->toBe(SECRET_CANARY);
});

it('refuses an empty secret, without naming it', function () {
    expect(fn () => new Secret(''))->toThrow(InvalidArgumentException::class);
});

it('has no string or JSON form', function () {
    $secret = new Secret(SECRET_CANARY);

    expect(method_exists($secret, '__toString'))->toBeFalse()
        ->and($secret instanceof Stringable)->toBeFalse()
        ->and($secret instanceof JsonSerializable)->toBeFalse()
        ->and(fn () => (string) $secret)->toThrow(Error::class)
        ->and(json_encode($secret))->not->toContain(SECRET_CANARY);
});

it('shows the canary in no dump, export or print', function () {
    $secret = new Secret(SECRET_CANARY);

    ob_start();
    var_dump($secret);
    print_r($secret);
    var_export($secret);
    $dumped = (string) ob_get_clean();

    expect($dumped)->not->toContain(SECRET_CANARY)
        ->and($dumped)->toContain('[redacted]')
        ->and(print_r([$secret], true))->not->toContain(SECRET_CANARY)
        ->and(json_encode(['context' => $secret]))->not->toContain(SECRET_CANARY);
});

it('cannot be serialized or unserialized (queue payloads, caches, sessions)', function () {
    $secret = new Secret(SECRET_CANARY);

    expect(fn () => serialize($secret))->toThrow(LogicException::class)
        ->and(fn () => unserialize('O:'.strlen(Secret::class).':"'.Secret::class.'":0:{}'))->toThrow(LogicException::class);
});

it('is marked #[SensitiveParameter] on the constructor, so a trace never carries the value', function () {
    $parameter = (new ReflectionMethod(Secret::class, '__construct'))->getParameters()[0];

    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('two secrets with the same value are two objects; equality is a method that never reveals', function () {
    expect((new Secret('a-value-1'))->equals(new Secret('a-value-1')))->toBeTrue()
        ->and((new Secret('a-value-1'))->equals(new Secret('a-value-2')))->toBeFalse();
});
