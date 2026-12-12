<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;

/*
 * Connect V5a (ADR 0012 4., 7.; V4a security review S2): a tenant's allowed
 * return origins. An entry is an origin and nothing more — scheme, host, port;
 * an address matches it only when all three are equal, after the address has
 * been taken apart the way a browser would and refused if it could be read two
 * ways.
 */

it('reads an https origin and writes it back in one canonical form', function (string $entry, string $canonical) {
    expect(ReturnOrigin::parse($entry)?->value())->toBe($canonical);
})->with([
    ['https://vemoa.app', 'https://vemoa.app'],
    ['HTTPS://Book.Vemoa.App/', 'https://book.vemoa.app'],
    ['https://vemoa.app:443', 'https://vemoa.app'],
    ['https://vemoa.app:8443', 'https://vemoa.app:8443'],
    // a native app's own scheme, for the onboarding deep link (ADR 0012 4.)
    ['com.vemoa.business://onboarding', 'com.vemoa.business://onboarding'],
    ['App.Vemoa.Business://Onboarding', 'app.vemoa.business://onboarding'],
]);

it('refuses what is not an origin, or not one a browser may be sent back to', function (string $entry) {
    expect(ReturnOrigin::parse($entry))->toBeNull();
})->with([
    'plain http' => ['http://vemoa.app'],
    'a path' => ['https://vemoa.app/booking'],
    'a query' => ['https://vemoa.app?x=1'],
    'a fragment' => ['https://vemoa.app#x'],
    'user info' => ['https://user@vemoa.app'],
    'a wildcard' => ['https://*.vemoa.app'],
    'a bare host' => ['vemoa.app'],
    'javascript' => ['javascript://vemoa.app'],
    'data' => ['data://vemoa.app'],
    'file' => ['file://vemoa.app'],
    'intent' => ['intent://vemoa.app'],
    'a port out of range' => ['https://vemoa.app:70000'],
    'a backslash' => ['https://vemoa.app\\evil.test'],
    'whitespace' => ['https://vemoa .app'],
    'an empty label' => ['https://vemoa..app'],
    'a label ending in a dash' => ['https://vemoa-.app'],
    'nothing' => [''],
    // review: an app's own scheme is reverse-DNS (has a dot) — a bare word
    // can be claimed by any app, and the browsers' own trampolines open
    // another browser with whatever follows.
    'a bare custom scheme' => ['vemoa://onboarding'],
    'Safari trampoline' => ['x-safari-https://vemoa.app'],
    'Chrome trampoline' => ['googlechromes://vemoa.app'],
    'Firefox trampoline' => ['firefox.focus://vemoa.app'],
    'Edge trampoline' => ['microsoft-edge-https://vemoa.app'],
    'Opera trampoline' => ['opera.http://vemoa.app'],
    'App Store' => ['itms-apps://vemoa.app'],
]);

it('takes the origin of a full address, and of nothing that could be read two ways', function (string $url, ?string $origin) {
    expect(ReturnOrigin::ofUrl($url)?->value())->toBe($origin);
})->with([
    ['https://vemoa.app/booking/1/paid?x=1#y', 'https://vemoa.app'],
    ['https://Vemoa.App:443/ok', 'https://vemoa.app'],
    ['com.vemoa.business://onboarding/done?m=1', 'com.vemoa.business://onboarding'],
    'user info hides the real host' => ['https://vemoa.app@evil.test/ok', null],
    'a backslash a browser reads as a slash' => ['https://evil.test\\@vemoa.app/ok', null],
    'a control character' => ["https://vemoa.app/ok\n", null],
    'a space' => ['https://vemoa.app/o k', null],
    'no host' => ['https:///ok', null],
    'http' => ['http://vemoa.app/ok', null],
    'protocol-relative' => ['//vemoa.app/ok', null],
]);

it('tells a web origin from an app scheme', function () {
    expect(ReturnOrigin::parse('https://vemoa.app')?->isWeb())->toBeTrue()
        ->and(ReturnOrigin::parse('com.vemoa.business://onboarding')?->isWeb())->toBeFalse();
});
