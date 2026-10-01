<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * SHOULD #7 (packet 2 review): `WebhookEndpoints::revealFirstSigningKey()` is
 * ADR 0003 §2 step 6's one carve-out — an `admin`, not only an `owner`, may
 * read an endpoint's ORIGINAL key, but only because `DatabaseIntegrationSetups
 * ::revealKey()` has already confirmed the "once" and "this setup's own
 * endpoint" halves of the rule before ever calling it.
 *
 * A second caller under `app/` would reach the same admin-gated reveal
 * without either guarantee holding — any admin-gated code path for any
 * endpoint, independent of a wizard setup, the same opening `ServiceClient
 * CreateHasOneCallerTest` closes for the row ADR 0003 §2's own
 * `pending_ventsso` rule depends on.
 */
it('app/ alatt csak a DatabaseIntegrationSetups hívja a revealFirstSigningKey()-t', function () {
    $violations = [];

    $patterns = ['->revealFirstSigningKey(', '::revealFirstSigningKey('];

    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        if (str_contains($file->getRelativePathname(), 'Integrations/Infrastructure/DatabaseIntegrationSetups.php')) {
            continue;
        }

        // The interface and its implementation DECLARE the method; neither
        // is a call site.
        if (str_contains($file->getRelativePathname(), 'Webhooks/Domain/Contracts/WebhookEndpoints.php')
            || str_contains($file->getRelativePathname(), 'Webhooks/Infrastructure/DatabaseWebhookEndpoints.php')) {
            continue;
        }

        // The CODE, not the comment — a docblock explaining this rule
        // necessarily names the method it is about, and a guard that trips
        // on its own explanation is noise, not a guard (the same reading
        // `TenantDirectoryTest` gives this).
        $code = '';

        foreach (token_get_all($file->getContents()) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        foreach ($patterns as $pattern) {
            if (str_contains($code, $pattern)) {
                $violations[] = $file->getRelativePathname().' → '.$pattern;
            }
        }
    }

    expect($violations)->toBe([]);
});
