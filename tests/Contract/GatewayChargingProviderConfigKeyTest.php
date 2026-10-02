<?php

declare(strict_types=1);

/**
 * `DatabaseGatewayStopHistory::chargingProvider()` and
 * `DatabasePayments::providerName()` answer the SAME question — which
 * provider this deployment actually charges through — and HUMAN-QUEUE #95
 * (PR #101 review, BLOCKING B2; round 2 NIT) depends on them staying in
 * lockstep: `GatewayStopHistory::intervals()` is filtered to the charging
 * provider precisely so a stop on an unrelated account never extends (b)'s
 * window or shortens (e)'s ladder days, and that only holds while both
 * methods read `ventpay.payments.driver` and nothing else.
 *
 * The two classes cannot share a helper without a dependency neither module
 * boundary allows (`DatabaseGatewayStopHistory` and `DatabasePayments` are
 * both Payments\Infrastructure, siblings, not a Domain either could depend
 * on without the other becoming one) — so this contract test is what keeps
 * them from drifting apart silently, by reading the config key each one
 * names, in its own source.
 */
it('a DatabaseGatewayStopHistory és a DatabasePayments ugyanazt a config kulcsot olvassa a terhelő szolgáltatóhoz', function () {
    $stopHistory = file_get_contents(base_path('app/Modules/Payments/Infrastructure/DatabaseGatewayStopHistory.php'));
    $payments = file_get_contents(base_path('app/Modules/Payments/Infrastructure/DatabasePayments.php'));

    expect($stopHistory)->not->toBeFalse()
        ->and($payments)->not->toBeFalse();

    preg_match("/private function chargingProvider\(\): string\s*\{\s*return \(string\) Config::get\('([^']+)'/", (string) $stopHistory, $stopHistoryMatch);
    preg_match("/private function providerName\(\): string\s*\{\s*return \(string\) Config::get\('([^']+)'/", (string) $payments, $paymentsMatch);

    expect(array_key_exists(1, $stopHistoryMatch))
        ->toBeTrue('DatabaseGatewayStopHistory::chargingProvider() nem a várt Config::get(...) alakban olvas — a minta nem talált rá.');
    expect(array_key_exists(1, $paymentsMatch))
        ->toBeTrue('DatabasePayments::providerName() nem a várt Config::get(...) alakban olvas — a minta nem talált rá.');

    expect($stopHistoryMatch[1])->toBe($paymentsMatch[1])
        ->and($stopHistoryMatch[1])->toBe('ventpay.payments.driver');
});
