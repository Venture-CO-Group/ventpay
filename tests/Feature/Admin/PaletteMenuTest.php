<?php

declare(strict_types=1);

use App\Modules\Admin\Application\PaletteMenu;
use App\Modules\Identity\Domain\SsoIdentity;

/**
 * A paletta „Ugrás" és „Műveletek" szekciója szerveroldalon, szerepkör szerint
 * szűrve (ADR 0010): egy szerep nem kap olyan képernyőt, ami 403-at adna.
 */
it('szerepkörönként pontosan azt a képernyőt kínálja, amit az útvonal enged', function (string $role, array $expected) {
    $keys = array_column(PaletteMenu::for(new SsoIdentity('sso-x', roles: [$role]), true)['go'], 'key');

    expect($keys)->toBe($expected);
})->with([
    'readonly' => ['readonly', ['dashboard', 'subscriptions']],
    'support' => ['support', ['dashboard', 'subscriptions', 'customers']],
    'finance' => ['finance', ['dashboard', 'subscriptions', 'customers', 'documents', 'payments', 'dunning', 'ledger', 'tokens', 'catalog']],
    'admin' => ['admin', ['dashboard', 'subscriptions', 'customers', 'documents', 'payments', 'dunning', 'ledger', 'tokens', 'catalog', 'integrations', 'audit']],
    'owner' => ['owner', ['dashboard', 'subscriptions', 'customers', 'documents', 'payments', 'dunning', 'ledger', 'tokens', 'catalog', 'integrations', 'audit', 'connectors', 'platform']],
]);

it('a wizard kikapcsolva nem kerül a palettára', function () {
    $keys = array_column(PaletteMenu::for(new SsoIdentity('sso-x', roles: ['owner']), false)['go'], 'key');

    expect($keys)->not->toContain('integrations');
});

it('a paletta minden bejegyzése létező GET útvonalra mutat', function () {
    foreach (PaletteMenu::for(new SsoIdentity('sso-x', roles: ['owner']), true)['go'] as $entry) {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => '/'.$r->uri() === $entry['href'] && in_array('GET', $r->methods(), true));

        expect($route)->not->toBeNull("{$entry['href']} nem létezik");
    }
});

it('a műveletek minden admin szerepnek szólnak', function () {
    expect(array_column(PaletteMenu::for(new SsoIdentity('sso-x', roles: ['readonly']), true)['actions'], 'key'))
        ->toBe(['switchMode', 'markAllRead']);
});
