<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Realtime broadcasts (M7.2) are nudges to open screens, and they leave the
 * domain through `broadcast(new …)`, which the outbox guard in
 * `KernelGuaranteesTest` does not see. So the other half is held here: a
 * broadcast is dispatched only (1) after the caller's transaction commits and
 * (2) inside its own try/catch — a dead Redis or Reverb must never throw out
 * of the state change the alarm describes.
 */
it('minden közvetítés commit után megy ki, saját védelemmel', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app/Modules'))->name('*.php') as $file) {
        $contents = $file->getContents();

        // The event itself: it must not lean on Laravel's own after-commit
        // deferral, whose queue push runs outside any guard of ours.
        if (preg_match('/implements\s+[^{]*\bShouldBroadcast(Now)?\b/', $contents) === 1
            && preg_match('/\$afterCommit\s*=\s*true/', $contents) === 1) {
            $offenders[] = $file->getRelativePathname().' — $afterCommit = true';
        }

        // The dispatch site.
        if (preg_match('/(?<![A-Za-z0-9_])broadcast\(\s*new\s|(?<![A-Za-z0-9_])broadcast\(\s*\$/', $contents) === 1
            && (! str_contains($contents, 'afterCommit(') || ! str_contains($contents, 'catch (Throwable'))) {
            $offenders[] = $file->getRelativePathname().' — broadcast() outside afterCommit() + catch';
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek: a harang közvetítése létezik', function () {
    $sites = array_filter(
        iterator_to_array((new Finder)->files()->in(base_path('app/Modules'))->name('*.php')->contains('broadcast(')),
    );

    expect($sites)->not->toBe([]);
});
