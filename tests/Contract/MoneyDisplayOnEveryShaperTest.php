<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * HUMAN-QUEUE #98 (owner decision, 2026-10-01): every `/v1` RESPONSE object
 * shaped like `Money` — exactly `amount_minor` + `currency`, optionally with
 * `display` already beside them — must actually carry `display` (general
 * review, PR #106 follow-up: a per-endpoint `assertJsonPath` for each of
 * `TokenOrderController`, `SubscriptionPreviewController`,
 * `ReportingController` and the token-package shapers would have caught the
 * same four places this packet touched, but not a FIFTH response nobody
 * remembered to check by hand — a WALKER over the OpenAPI document is the
 * preferred form precisely because it does not need remembering).
 *
 * "SHAPED LIKE Money" IS DELIBERATELY NARROW: an object whose own property
 * set, once `amount_minor`/`currency`/`display` are set aside, is EMPTY.
 * `Price` (`docs/openapi/ventpay-v1.yaml`) carries a flat `amount_minor` and
 * a `currency` of its own ALONGSIDE `id`, `plan_version_id`, `interval`,
 * `model`, `tiers` and a nested `amount: Money` that already has `display` —
 * those two flat fields are a known, separately-tracked legacy duplication
 * (left open in HUMAN-QUEUE #98's own packet), not a Money object a client
 * reads in isolation. Flagging `Price` itself here would conflate "has a
 * stray amount_minor field" with "IS a Money shape", and would have forced a
 * decision this test is not the place to force.
 *
 * REQUEST BODIES ARE NOT WALKED. A client SENDS raw `amount_minor`/
 * `currency` — `POST /catalog/plan-versions/{version}/prices`'s body is the
 * clearest case — and a `display` field on an inbound schema would mean
 * nothing: there is no amount yet to format. `display` is a response-only
 * promise, so only response schemas (`2xx`) are in scope.
 */
function spec_schemas(): array
{
    /** @var array<string, mixed> $spec */
    $spec = Yaml::parse((string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml')));

    /** @var array<string, array<string, mixed>> $schemas */
    $schemas = $spec['components']['schemas'] ?? [];

    return $schemas;
}

/**
 * Walks every `2xx` PATH response — not `components.schemas` directly, and
 * not request bodies. Every schema this codebase actually serves is reached
 * from some operation's response, so walking paths alone finds the same
 * violations, keyed by the operation a reader can actually look up; a
 * schema reachable from NO response would not be a `/v1` shape a client
 * ever sees, which is exactly the thing this test is about.
 *
 * @param  array<string, mixed>  $spec
 * @return list<string>
 */
function money_display_violations(array $spec): array
{
    /** @var array<string, array<string, mixed>> $schemas */
    $schemas = $spec['components']['schemas'] ?? [];

    $violations = [];
    $refDepth = [];

    $walk = function (mixed $schema, string $path) use (&$walk, &$violations, $schemas, &$refDepth): void {
        if (! is_array($schema)) {
            return;
        }

        if (isset($schema['$ref'])) {
            $name = str_starts_with((string) $schema['$ref'], '#/components/schemas/')
                ? substr((string) $schema['$ref'], strlen('#/components/schemas/'))
                : null;

            // A ref loop (none exist today) stops here rather than recursing
            // forever — three visits of the same name is already more than
            // any real /v1 shape nests.
            if ($name === null || ($refDepth[$name] ?? 0) >= 3) {
                return;
            }

            $refDepth[$name] = ($refDepth[$name] ?? 0) + 1;
            $walk($schemas[$name] ?? [], "{$path} > {$name}");

            return;
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $part) {
                $walk($part, $path);
            }
        }

        if (($schema['type'] ?? null) === 'array' && isset($schema['items'])) {
            $walk($schema['items'], "{$path}[]");
        }

        /** @var array<string, mixed> $properties */
        $properties = $schema['properties'] ?? [];

        if ($properties !== []) {
            $ownKeys = array_keys($properties);
            $extra = array_diff($ownKeys, ['amount_minor', 'currency', 'display']);

            if ($extra === [] && in_array('amount_minor', $ownKeys, true) && in_array('currency', $ownKeys, true)
                && ! array_key_exists('display', $properties)) {
                $violations[] = $path;
            }

            foreach ($properties as $name => $definition) {
                $walk($definition, "{$path}.{$name}");
            }
        }

        if (is_array($schema['additionalProperties'] ?? null)) {
            $walk($schema['additionalProperties'], "{$path}{}");
        }
    };

    /** @var array<string, array<string, mixed>> $paths */
    $paths = $spec['paths'] ?? [];

    foreach ($paths as $pathUrl => $methods) {
        if (! is_array($methods)) {
            continue;
        }

        foreach ($methods as $method => $operation) {
            if (! is_array($operation) || ! isset($operation['operationId'])) {
                continue;
            }

            foreach ((array) ($operation['responses'] ?? []) as $status => $response) {
                $schema = is_array($response) ? ($response['content']['application/json']['schema'] ?? null) : null;

                if (preg_match('/^2\d\d$/', (string) $status) === 1 && is_array($schema)) {
                    $walk($schema, "{$operation['operationId']} {$status}");
                }
            }
        }
    }

    return array_values(array_unique($violations));
}

it('minden /v1 válasz-sémában a tiszta Money-alak (csak amount_minor + currency) mellett ott a display', function () {
    /** @var array<string, mixed> $spec */
    $spec = Yaml::parse((string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml')));

    expect(money_display_violations($spec))->toBe([]);
});

it('a `Price` séma SAJÁT, lapos amount_minor/currency párja szándékosan kívül marad — a döntés nyitott, nem elfelejtett', function () {
    $schemas = spec_schemas();

    expect($schemas['Price']['properties'] ?? null)->toHaveKeys(['amount_minor', 'currency', 'amount'])
        ->and($schemas['Price']['properties']['amount_minor'])->not->toHaveKey('display')
        ->and($schemas['Price']['properties']['amount'])->toHaveKey('allOf');
});

it('az őr tényleg megszólal — egy szintetikus Money-alak display nélkül a válaszban', function () {
    $spec = [
        'components' => ['schemas' => [
            'Thing' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'price' => [
                        'type' => 'object',
                        'properties' => [
                            'amount_minor' => ['type' => 'integer'],
                            'currency' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ]],
        'paths' => [
            '/things' => [
                'get' => [
                    'operationId' => 'getThing',
                    'responses' => [
                        '200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Thing']]]],
                    ],
                ],
            ],
        ],
    ];

    expect(money_display_violations($spec))->toBe(['getThing 200 > Thing.price']);
});

it('az őr nem szól egy többmezős objektumra, aminek csak VAN amount_minor/currency mezője — az nem Money-alak', function () {
    $spec = [
        'components' => ['schemas' => [
            'Thing' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'amount_minor' => ['type' => 'integer'],
                    'currency' => ['type' => 'string'],
                    'interval' => ['type' => 'string'],
                ],
            ],
        ]],
        'paths' => [
            '/things' => [
                'get' => [
                    'operationId' => 'getThing',
                    'responses' => [
                        '200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Thing']]]],
                    ],
                ],
            ],
        ],
    ];

    expect(money_display_violations($spec))->toBe([]);
});

it('az őr nem nézi a kérés törzsét — csak a 2xx válaszokat', function () {
    $spec = [
        'paths' => [
            '/things' => [
                'post' => [
                    'operationId' => 'createThing',
                    'requestBody' => ['content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'properties' => [
                            'amount_minor' => ['type' => 'integer'],
                            'currency' => ['type' => 'string'],
                        ],
                    ]]]],
                    'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]]]]]],
                ],
            ],
        ],
    ];

    expect(money_display_violations($spec))->toBe([]);
});
