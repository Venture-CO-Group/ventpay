<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Money;
use Symfony\Component\Finder\Finder;

it('a Money nem fogad el és nem ad vissza floatot', function () {
    $reflection = new ReflectionClass(Money::class);
    $offenders = [];

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $returnType = (string) $method->getReturnType();

        if (str_contains($returnType, 'float')) {
            $offenders[] = $method->getName().'(): '.$returnType;
        }

        foreach ($method->getParameters() as $parameter) {
            if (str_contains((string) $parameter->getType(), 'float')) {
                $offenders[] = $method->getName().'($'.$parameter->getName().')';
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a Money immutábilis', function () {
    $reflection = new ReflectionClass(Money::class);

    expect($reflection->isReadOnly())->toBeTrue()
        ->and($reflection->isFinal())->toBeTrue();

    foreach ($reflection->getProperties() as $property) {
        expect($property->isReadOnly())->toBeTrue();
    }
});

it('a Money konstruktora nem hívható kívülről — a named constructor a kapu', function () {
    expect((new ReflectionClass(Money::class))->getConstructor()?->isPrivate())->toBeTrue();
});

it('a pénzt számoló kód nem használ PHP kerekítést', function () {
    // round(), floor(), ceil(), number_format() és az intdiv-en túli float
    // aritmetika mind kerekítési hibát visz be; a kerekítés egy helyen van.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules/Platform/Domain/Money'))->name('*.php');

    foreach ($finder as $file) {
        if ($file->getFilename() === 'Rounding.php') {
            continue;
        }

        foreach (['round(', 'floor(', 'ceil(', 'number_format(', '(float)', 'floatval('] as $needle) {
            if (str_contains($file->getContents(), $needle)) {
                $offenders[] = $file->getFilename().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a kerekítés bcmath-tal számol, nem lebegőpontosan', function () {
    $rounding = file_get_contents(base_path('app/Modules/Platform/Domain/Money/Rounding.php'));

    expect($rounding)->toContain('bcmul')
        ->and($rounding)->toContain('bcdiv')
        ->and($rounding)->not->toContain('round(')
        ->and($rounding)->not->toContain('(float)');
});

it('a pénzoszlop bigint és char(3), soha nem decimal', function () {
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('database/migrations'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['->decimal(', '->float(', '->double(', '->unsignedDecimal(', 'numeric('] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }

        // Egy amount_minor oszlop csak bigInteger lehet.
        if (preg_match_all('/->(\w+)\(\'(\w*amount_minor\w*)\'/', $contents, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                if ($match[1] !== 'bigInteger') {
                    $offenders[] = $file->getRelativePathname().": {$match[2]} is {$match[1]}";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
