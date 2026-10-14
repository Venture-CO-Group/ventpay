<?php

declare(strict_types=1);

use App\Modules\Dunning\Application\ApplyDisputeLost;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Log;

/**
 * HUMAN-QUEUE #96 (b), PR #102 review, round 3: the job that carries a lost
 * dispute's subscription consequence away from the outbox relay, so a
 * retryable case (an expired-but-unswept trial, a concurrent write) never
 * holds back the SAME event's other listeners — the ledger, Entitlements'
 * cache invalidation, the webhook fan-out.
 *
 * The step logic itself — read fresh, skip what is already reached — is
 * `MoveSubscriptionForLostDispute`, exercised end to end in
 * `DisputeLostSubscriptionTest.php` (the (e3) and (f) cases). This file is
 * about the JOB'S OWN shape: how long it keeps trying, and what it leaves
 * behind when it gives up.
 */
it('az ütemterv a KONFIGURÁCIÓBÓL jön, és legalább két órát fed le — az óránkénti próbaidő-seprés fölé', function () {
    $backoff = (new ApplyDisputeLost('t', 'd', 's', Mode::Test))->backoff();

    expect($backoff)->not->toBeEmpty();

    $cumulativeSeconds = array_sum($backoff);

    // Két óra a kért alsó határ (a söprés órás ütemezése fölé, egy biztonsági
    // ráhagyással); az ÜTEMEZETT érték ennél jóval bővebb, de a kérés csak az
    // alsó korlátot mondja ki.
    expect($cumulativeSeconds)->toBeGreaterThanOrEqual(2 * 3600);

    // Ahányszor a queue próbálkozik, annyiszor kérdezünk — a `backoff()` egy
    // elemmel kevesebb várakozást ad, mint ahány próbálkozás van (az első
    // próbálkozás előtt nincs várakozás).
    expect((new ApplyDisputeLost('t', 'd', 's', Mode::Test))->tries)
        ->toBe(count($backoff) + 1);
});

it('a tries SZÁRMAZTATOTT az ütemtervből, nem egy külön, elcsúszható szám (PR #102 review NIT)', function () {
    // A korábbi alak két független konfigurációs értéket tartott
    // (`max_attempts` és `backoff_seconds`), amik — bár ÉPPEN egyeztek —
    // semmi nem kötötte össze: egy később bővített ütemterv `max_attempts`
    // bővítése nélkül csendben alulszámolt volna. A `tries` mostantól mindig
    // `count($backoff) + 1`, akármilyen hosszú az ütemterv.
    config()->set('ventpay.dunning.dispute_lost_retry.backoff_seconds', [1, 2, 3]);
    expect((new ApplyDisputeLost('t', 'd', 's', Mode::Test))->tries)->toBe(4);

    config()->set('ventpay.dunning.dispute_lost_retry.backoff_seconds', [1, 2, 3, 4, 5]);
    expect((new ApplyDisputeLost('t', 'd', 's', Mode::Test))->tries)->toBe(6);
});

it('a feladás nyomot hagy, és megnevezi a vitát és az előfizetést', function () {
    Log::spy();

    (new ApplyDisputeLost('t-1', 'd-1', 's-1', Mode::Test))->failed(new RuntimeException('mindegy'));

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'subscription consequence')
            && $context['tenant_id'] === 't-1'
            && $context['dispute_id'] === 'd-1'
            && $context['subscription_id'] === 's-1'
    );
});

it('a job egy dispute-ra egyedi — két kiadás ugyanarra a vitára ugyanazt a zár-kulcsot adja', function () {
    $first = new ApplyDisputeLost('t-1', 'd-1', 's-1', Mode::Test);
    $second = new ApplyDisputeLost('t-1', 'd-1', 's-2', Mode::Test);

    // Szándékosan a (tenant, dispute) a kulcs, nem a subscription: a
    // listener egyetlen dispute-ra egyszer dönt a retryable útról, és két
    // dispatch ugyanarra a vitára — bármi is álljon a subscription mezőben —
    // ugyanazt a folyamatban lévő próbálkozást fedi.
    expect($first->uniqueId())->toBe($second->uniqueId())
        ->and($first->uniqueId())->toBe('t-1:d-1');

    $differentTenant = new ApplyDisputeLost('t-2', 'd-1', 's-1', Mode::Test);

    expect($differentTenant->uniqueId())->not->toBe($first->uniqueId());
});
