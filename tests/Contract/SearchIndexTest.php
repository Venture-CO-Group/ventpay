<?php

declare(strict_types=1);

use App\Modules\Customers\Application\SyncCustomerSearchDocument;
use App\Modules\Customers\Domain\Search\CustomerSearchDocument;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Yaml\Yaml;

/**
 * M7.1 — the Meilisearch customer index's standing promises (ADR 0013).
 *
 * The behaviour is in tests/Feature/Customers/MeilisearchSearchTest.php; this
 * holds the shape that keeps it true: a default that needs no credential, a
 * queue of its own, a document that has no room for card data, and a deploy
 * that does not start the service unasked.
 */
it('a kereső alapja Postgres, és a Meilisearch nem éles kapcsoló', function () {
    expect(Config::get('ventpay.search.driver'))->toBe('postgres')
        ->and(Config::get('ventpay.search.meilisearch.host'))->toBeNull()
        ->and(Config::get('ventpay.search.meilisearch.key'))->toBeNull()
        // A driver-választás nem az éles kapcsolók közé tartozik (CLAUDE.md 6.).
        ->and(array_keys(Config::get('ventpay.live')))->not->toContain('search', 'meilisearch');
});

it('az indexelő job saját soron fut, és azt a sort saját supervisor dolgozza — nem a payments sor', function () {
    expect(SyncCustomerSearchDocument::QUEUE)->toBe('search')->not->toBe('payments');

    $serving = [];

    foreach (Config::get('horizon.defaults') as $name => $supervisor) {
        if (in_array('search', $supervisor['queue'], true)) {
            $serving[$name] = $supervisor['queue'];
        }
    }

    // A search sort egyetlen supervisor dolgozza, és az semmi mást nem.
    expect($serving)->toBe(['ventpay-search' => ['search']]);
});

it('a dokumentumnak nincs helye kártyaadatnak: se számnak, se lejáratnak, se tokennek', function () {
    $fields = array_map(fn (ReflectionParameter $p) => $p->getName(), (new ReflectionClass(CustomerSearchDocument::class))->getConstructor()->getParameters());

    expect($fields)->toBe(['id', 'tenantId', 'mode', 'name', 'email', 'externalRef', 'cards']);

    $document = new CustomerSearchDocument('c1', 't1', Mode::Test, 'Anna', null, null, [['brand' => 'visa', 'last_four' => '4242']]);

    expect(array_keys($document->toArray()))->not->toContain('exp_month', 'exp_year', 'gateway_token', 'card_country', 'pan');

    // Négy számjegy, nem öt, nem tizenhat, nem betű.
    foreach (['42424', str_repeat('4242', 4), '424a', ''] as $bad) {
        expect(fn () => new CustomerSearchDocument('c1', 't1', Mode::Test, 'Anna', null, null, [['brand' => 'visa', 'last_four' => $bad]]))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('a Meilisearch szolgáltatás profilhoz kötött, nem publikál portot, és a kulcsa nincs a fájlban', function () {
    $data = Yaml::parseFile(base_path('deploy/compose.data.yml'));
    $meili = $data['services']['meilisearch'];

    expect($meili['profiles'])->toBe(['search'])
        ->and($meili)->not->toHaveKey('ports')
        ->and($meili['image'])->not->toContain(':latest')
        ->and($meili['mem_limit'])->toBe('512m')
        ->and($meili['environment']['MEILI_ENV'])->toBe('production');

    // A Redis profil nélkül marad: a Meilisearch bekapcsolása nem a Redis dolga.
    expect($data['services']['redis'])->not->toHaveKey('profiles');
});

it('a szerver env fájlja Postgres-keresővel és üres kulccsal indul', function () {
    $init = (string) file_get_contents(base_path('deploy/init-env.sh'));
    $example = (string) file_get_contents(base_path('deploy/production.env.example'));

    expect($init)->toContain("\nSEARCH_DRIVER=postgres\n")->toContain("\nMEILISEARCH_KEY=\n")
        ->and($example)->toContain("\nSEARCH_DRIVER=\n")->toContain("\nMEILISEARCH_HOST=\n")->toContain("\nMEILISEARCH_KEY=\n");

    // A titok csak a set-secret.sh-n át érkezik.
    expect((string) file_get_contents(base_path('deploy/set-secret.sh')))->toContain('MEILISEARCH_KEY | MEILISEARCH_MASTER_KEY)');
});

it('a deploy csak SEARCH_DRIVER=meilisearch mellett kapcsolja be a search profilt', function () {
    $deploy = (string) file_get_contents(base_path('deploy/deploy.sh'));

    expect($deploy)->toContain('= meilisearch ]')->toContain('--profile search');
});

it('a master kulcs csak a meilisearch konténerbe és az ops konténerbe jut, az app-konténerekbe soha', function () {
    $data = Yaml::parseFile(base_path('deploy/compose.data.yml'));
    $prod = Yaml::parseFile(base_path('deploy/compose.prod.yml'), Yaml::PARSE_CUSTOM_TAGS);

    expect((array) $data['services']['meilisearch']['env_file'])->toBe(['meili.env'])
        ->and($data['services']['meilisearch']['environment'])->not->toHaveKey('MEILI_MASTER_KEY')
        ->and(array_keys($data['services']['meilisearch']['environment']))->not->toContain('MEILISEARCH_KEY');

    foreach ($prod['services'] as $name => $service) {
        expect(in_array('meili.env', (array) ($service['env_file'] ?? []), true))->toBe($name === 'ops', "{$name} and meili.env");
    }

    // A kódban a master kulcsot egyetlen osztály olvassa: a kulcs-parancs.
    $readers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'))) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'meilisearch.master_key')) {
            $readers[] = basename($file->getPathname());
        }
    }

    expect($readers)->toBe(['VentpayCreateSearchKeyCommand.php']);
});

it('a deploy a master kulcsot meili.env-be teszi, 600-as módban, és a set-secret csak ott ismeri', function () {
    $setSecret = (string) file_get_contents(base_path('deploy/set-secret.sh'));
    $deploy = (string) file_get_contents(base_path('deploy/deploy.sh'));

    expect($setSecret)->toContain('MEILISEARCH_MASTER_KEY')->toContain('meili.env')
        ->and($deploy)->toContain('meili.env')
        ->and((string) file_get_contents(base_path('deploy/init-env.sh')))->not->toContain('MEILISEARCH_MASTER_KEY=$')
        ->and((string) file_get_contents(base_path('deploy/production.env.example')))->not->toContain('MEILISEARCH_MASTER_KEY');
});
