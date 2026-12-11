<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/*
 * A 7. tiltás, szerződéses teszttel (ADR 0012 5., V2a első lépése): a `/v1`
 * leírásában nincs fizetési szolgáltató neve és nincs szolgáltatói azonosító
 * mintája. Eddig semmi nem mérte — a `ventpay-v1.yaml` tiszta volt, de csak
 * szokásból.
 *
 * Az egyetlen átlátszatlannak deklarált mező a `client_bootstrap`: az SDK-nak
 * szól, a tartalma egy base64url-blob, amit a fogyasztó app nem olvas. A
 * válaszokra ugyanez a minta a feature-tesztekben (`psp_leaks()`) fut.
 */

// `psp_leaks()`, `PSP_NAMES` and `PSP_ID_PATTERN` live in tests/Pest.php: the
// feature tests scan their responses with the same pattern.

it('a /v1 OpenAPI-leírásban nincs fizetési szolgáltató neve és szolgáltatói azonosító', function () {
    expect(psp_leaks((string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml'))))->toBe([]);
});

it('a generált SDK-típusokban sincs', function () {
    expect(psp_leaks((string) file_get_contents(base_path('sdk/ventpay-v1.ts'))))->toBe([]);
});

it('a Connect-tervezetben sincs — ami onnan átemelődik, már tisztán jön', function () {
    expect(psp_leaks((string) file_get_contents(base_path('docs/openapi/drafts/ventpay-v1-connect.yaml'))))->toBe([]);
});

it('a minta valóban fog: egy szolgáltató neve és egy azonosító-alak is fennakad', function () {
    expect(psp_leaks("description: paid through Stripe\nexample: acct_1Nv0FGQ9RKHgCVdK"))->toHaveCount(2)
        ->and(psp_leaks('example: cs_test_a1B2c3D4e5F6'))->toHaveCount(1)
        // ordinary words with an underscore are not ids
        ->and(psp_leaks('next_cursor: in_progress, re_open, price_list'))->toBe([]);
});

it('a client_bootstrap az egyetlen átlátszatlan mező — más séma nem hivatkozik rá', function () {
    $spec = Yaml::parseFile(base_path('docs/openapi/ventpay-v1.yaml'));
    $opaque = [];

    $walk = function (mixed $node) use (&$walk, &$opaque): void {
        if (! is_array($node)) {
            return;
        }

        foreach ((array) ($node['properties'] ?? []) as $name => $schema) {
            if (is_array($schema) && ($schema['format'] ?? null) === 'opaque') {
                $opaque[] = $name;
            }
        }

        foreach ($node as $child) {
            $walk($child);
        }
    };
    $walk($spec);

    expect(array_values(array_unique($opaque)))->toBe(['client_bootstrap']);
});
