<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;

it('a képességlista zárt', function () {
    expect(fn () => new InvoicerCapabilities(['stornoo']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new InvoicerCapabilities(['storno']))->supports('nincs_ilyen'))
        ->toThrow(InvalidArgumentException::class);
});

it('a require a hiányzó képességnél mond nemet', function () {
    $capabilities = new InvoicerCapabilities(['storno']);

    $capabilities->require('storno');

    // A NAV-jelentés a szolgáltatóé. Ha egy adapter nem tudja, azt ki kell
    // mondania, nem sikerként lejelentenie.
    expect(fn () => $capabilities->require('nav_reporting'))->toThrow(RuntimeException::class);
});
