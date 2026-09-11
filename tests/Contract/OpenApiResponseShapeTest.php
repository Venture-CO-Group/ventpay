<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * A séma és a válasz egy forrásból. A `/v1` befagy, és a `@venture/sdk` ebből
 * a fájlból generálódik — egy hibás séma nem dokumentációs pontatlanság,
 * hanem rossz alakú kliens minden fogyasztó appban.
 *
 * Ez a teszt nem a teljes OpenAPI-t validálja: azt őrzi, hogy a kimondott
 * kötelező mezők tényleg léteznek a sémafán, és hogy a válaszok nem egy másik
 * séma alá hivatkoznak.
 */
function openapi(): array
{
    /** @var array<string, mixed> $document */
    $document = Yaml::parseFile(base_path('docs/openapi/ventpay-v1.yaml'));

    return $document;
}

it('minden válasz-hivatkozás létező sémára mutat', function () {
    $document = openapi();
    $schemas = array_keys($document['components']['schemas']);

    $refs = [];
    array_walk_recursive($document['paths'], function (mixed $value, string $key) use (&$refs): void {
        if ($key === '$ref' && is_string($value)) {
            $refs[] = $value;
        }
    });

    expect($refs)->not->toBeEmpty();

    foreach ($refs as $ref) {
        [, , $section, $name] = explode('/', $ref);

        expect(array_keys($document['components'][$section] ?? []))
            ->toContain($name);
    }

    expect($schemas)->toContain('ProrationResult');
});

it('a dokumentált útvonalak megegyeznek a bejegyzett route-okkal', function () {
    // A path paraméter neve `{id}` volt, a route-é `{subscription}`. A
    // generált SDK-nak mindegy, a kézi olvasónak nem — és a kettő
    // szétcsúszása az első jele annak, hogy a séma már nem a valóságot írja.
    $documented = array_keys(openapi()['paths']);

    $registered = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): string => '/'.$route->uri())
        ->filter(fn (string $uri): bool => str_starts_with($uri, '/v1/subscriptions/'))
        ->map(fn (string $uri): string => str_replace('/v1', '', $uri))
        ->unique()
        ->values()
        ->all();

    foreach ($registered as $uri) {
        expect($documented)->toContain($uri);
    }
});

it('a /change válasza nem a preview sémáját ígéri', function () {
    // A kontroller az előfizetés új állapotát is visszaadja, az arányosítást
    // a `proration` alatt. Korábban a séma `ProrationResult`-ot mondott, azaz
    // `{lines, period_net}`-et a gyökérben — ebből generálva az SDK rossz
    // alakot kapott volna.
    $change = openapi()['paths']['/subscriptions/{subscription}/change']['post'];
    $schema = $change['responses']['200']['content']['application/json']['schema'];

    expect($schema['properties']['data']['$ref'])
        ->toBe('#/components/schemas/SubscriptionChangeResult');

    $result = openapi()['components']['schemas']['SubscriptionChangeResult'];

    expect($result['required'])->toContain('proration')
        ->and($result['properties']['proration']['$ref'])
        ->toBe('#/components/schemas/ProrationResult');
});

it('az arányosítási sor sémája a tényleges mezőneveket hordozza', function () {
    // A `net` és a `days` át lettek nevezve, mert mindkettő a rosszabbik
    // olvasatot sugallta. A séma és a kontroller nem csúszhat szét.
    $line = openapi()['components']['schemas']['ProrationLine'];
    $result = openapi()['components']['schemas']['ProrationResult'];

    expect(array_keys($line['properties']))
        ->toContain('remaining_days', 'tax_point_at', 'prorated_at', 'period_start', 'period_end')
        ->not->toContain('days')
        ->and(array_keys($result['properties']))->toContain('period_net')
        ->not->toContain('net');
});
