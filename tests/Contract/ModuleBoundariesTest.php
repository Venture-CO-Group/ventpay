<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

$modules = [
    'Platform', 'Identity', 'Customers', 'Catalog', 'Subscriptions', 'Metering',
    'Billing', 'Tax', 'Payments', 'Invoicing', 'Ledger', 'Dunning', 'Fx',
    'Entitlements', 'Webhooks', 'Reporting', 'Admin', 'Integrations',
];

it('nem lép át modulhatárt Application, Infrastructure vagy Http névtéren', function () use ($modules) {
    $violations = [];

    foreach ($modules as $module) {
        $path = base_path("app/Modules/{$module}");

        if (! is_dir($path)) {
            continue;
        }

        $finder = (new Finder)->files()->in($path)->name('*.php');

        foreach ($finder as $file) {
            $contents = $file->getContents();

            foreach ($modules as $other) {
                if ($other === $module) {
                    continue;
                }

                // Http too (HUMAN-QUEUE #158): the one shared HTTP piece, the
                // RFC 7807 builder, lives outside the modules in App\Http\Problem.
                foreach (['Application', 'Infrastructure', 'Http'] as $layer) {
                    $needle = "App\\Modules\\{$other}\\{$layer}";

                    if (str_contains($contents, $needle)) {
                        $violations[] = "{$module}: {$file->getRelativePathname()} → {$needle}";
                    }
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('a Domain réteg nem importál Infrastructure vagy Http névteret', function () use ($modules) {
    $violations = [];

    foreach ($modules as $module) {
        $path = base_path("app/Modules/{$module}/Domain");

        if (! is_dir($path)) {
            continue;
        }

        $finder = (new Finder)->files()->in($path)->name('*.php');

        foreach ($finder as $file) {
            $contents = $file->getContents();

            foreach (['Infrastructure', 'Http'] as $layer) {
                if (str_contains($contents, "\\{$layer}\\")) {
                    $violations[] = "{$module}/Domain: {$file->getRelativePathname()} → {$layer}";
                }
            }
        }
    }

    expect($violations)->toBe([]);
});
