<?php

declare(strict_types=1);

/**
 * ventPay's release notes for ventHub (`GET /changelog.json`, the family's
 * changelog feed contract): `{ entries: [{id, version, title, body, kind,
 * published_at, url}] }`, public, cookie-free, newest first.
 *
 * The entries are product content a person writes (`resources/changelog.json`);
 * what the endpoint owes is that nothing malformed, nothing with markup and no
 * link off ventPay's own domain ever leaves it.
 */
beforeEach(function () {
    $this->feed = sys_get_temp_dir().'/ventpay-changelog-'.bin2hex(random_bytes(4)).'.json';
    config()->set('ventpay.changelog.path', $this->feed);
    config()->set('app.url', 'https://pay.ventureco.app');
});

afterEach(fn () => @unlink($this->feed));

function changelog_write(array $entries): void
{
    file_put_contents(test()->feed, json_encode(['entries' => $entries], JSON_THROW_ON_ERROR));
}

function changelog_entry(array $overrides = []): array
{
    return $overrides + [
        'id' => '2026-12-01',
        'version' => '1.41',
        'title' => 'Gross prices',
        'body' => 'A price can now include VAT.',
        'kind' => 'feature',
        'published_at' => '2026-12-01T09:00:00Z',
        'url' => 'https://pay.ventureco.app/changelog/1.41',
    ];
}

it('a bejegyzéseket a szerződés alakjában adja, a legújabbal kezdve, süti nélkül', function () {
    changelog_write([
        changelog_entry(['id' => 'older', 'published_at' => '2026-11-01T09:00:00Z', 'kind' => 'fix']),
        changelog_entry(),
    ]);

    $response = $this->get('/changelog.json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['entries' => [
            changelog_entry(),
            changelog_entry(['id' => 'older', 'published_at' => '2026-11-01T09:00:00Z', 'kind' => 'fix']),
        ]]);

    expect($response->headers->getCookies())->toBe([])
        ->and((string) $response->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=300');
});

it('a hibás bejegyzést kihagyja, a többit adja', function (array $bad) {
    changelog_write([changelog_entry($bad), changelog_entry(['id' => 'good'])]);

    $this->get('/changelog.json')->assertOk()
        ->assertJsonCount(1, 'entries')
        ->assertJsonPath('entries.0.id', 'good');
})->with([
    'ismeretlen fajta' => [['kind' => 'breaking']],
    'rossz azonosító' => [['id' => 'has space']],
    'túl hosszú azonosító' => [['id' => str_repeat('a', 65)]],
    'üres cím' => [['title' => '']],
    'nem dátum' => [['published_at' => 'tegnap']],
    'nem szöveg' => [['body' => ['x']]],
]);

it('a jelölést kiveszi a szövegből', function () {
    changelog_write([changelog_entry(['title' => '<b>Gross</b> prices', 'body' => 'Now <script>alert(1)</script>with VAT.'])]);

    $this->get('/changelog.json')->assertOk()
        ->assertJsonPath('entries.0.title', 'Gross prices')
        ->assertJsonPath('entries.0.body', 'Now alert(1)with VAT.');
});

it('idegen domainre mutató linket nem ad ki — a bejegyzés link nélkül marad', function (string $url) {
    changelog_write([changelog_entry(['url' => $url])]);

    $entry = $this->get('/changelog.json')->assertOk()->json('entries.0');

    expect($entry)->not->toHaveKey('url')
        ->and($entry['id'])->toBe('2026-12-01');
})->with([
    'idegen' => 'https://evil.example/changelog',
    'hasonló végű' => 'https://evilpay.ventureco.app.evil.example/x',
    'http' => 'http://pay.ventureco.app/changelog',
    'userinfo' => 'https://pay.ventureco.app@evil.example/x',
    'javascript' => 'javascript:alert(1)',
]);

it('a saját domain aldomainje elfogadott', function () {
    changelog_write([changelog_entry(['url' => 'https://docs.pay.ventureco.app/changelog/1.41'])]);

    $this->get('/changelog.json')->assertOk()->assertJsonPath('entries.0.url', 'https://docs.pay.ventureco.app/changelog/1.41');
});

it('hiányzó vagy értelmezhetetlen fájlra üres lista, nem hiba', function () {
    $this->get('/changelog.json')->assertOk()->assertExactJson(['entries' => []]);

    file_put_contents($this->feed, '{not json');
    $this->get('/changelog.json')->assertOk()->assertExactJson(['entries' => []]);
});

it('a szállított fájl érvényes, és minden bejegyzése átmegy', function () {
    config()->set('ventpay.changelog.path', resource_path('changelog.json'));
    $raw = json_decode((string) file_get_contents(resource_path('changelog.json')), true, 512, JSON_THROW_ON_ERROR);

    $this->get('/changelog.json')->assertOk()->assertJsonCount(count($raw['entries']), 'entries');
});
