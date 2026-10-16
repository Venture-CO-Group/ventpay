<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Webhooks\Domain\PublishedPayload;
use Illuminate\Support\Facades\Config;
use Tests\Doubles\RefusesUnrecordedPublishedFields;

/**
 * Amit egy publikált esemény VISZ, az a szerződés része.
 *
 * A `PublishedPayload` engedélyező lista (HUMAN-QUEUE #64): pontosan az esemény
 * rögzített mezői mennek ki. Ha egy kibocsátó holnap `customer_email`-t vagy
 * `ip`-t tesz egy publikált esemény payloadjába, az nem hagyja el a rendszert.
 *
 * A fordított irány a `Tests\Doubles\RefusesUnrecordedPublishedFields` dolga:
 * minden teszt alatt rögzített publikálható esemény minden mezője vagy a
 * listán van, vagy belső — különben a teszt bukik. Egy új mező így nem tűnik
 * el szó nélkül a webhookból; döntés, és valakinek meg kell hoznia.
 *
 * A listák a KONFIGURÁCIÓBAN élnek (`ventpay.webhooks.published_fields`),
 * mert két helyen kellenek: itt, és azokban a tesztekben, amik egy VALÓDI
 * payload kulcshalmazát vetik össze a szerződéssel. A második fajta hiányzott,
 * amikor egy helyesbítő két könyvelési belsősége szó nélkül átlépte a bizalmi
 * határt.
 *
 * @return array<string, list<string>>
 */
function published_fields(): array
{
    /** @var array<string, list<string>> $fields */
    $fields = Config::get('ventpay.webhooks.published_fields', []);

    return $fields;
}

it('minden publikálható eseménynek van rögzített mezőlistája', function () {
    /** @var list<string> $deliverable */
    $deliverable = Config::get('ventpay.webhooks.deliverable', []);

    $undocumented = array_values(array_diff($deliverable, array_keys(published_fields())));

    expect($undocumented)->toBe([], implode("\n", [
        'Publikálható esemény rögzített mezőlista nélkül: '.implode(', ', $undocumented),
        'Ami egy publikált esemény payloadjában van, az a SZERZŐDÉS része — és a',
        'kockázat nem a következő prózamező, hanem a következő adatmező.',
    ]));
});

it('a lista nem hivatkozik nem publikálható eseményre', function () {
    /** @var list<string> $deliverable */
    $deliverable = Config::get('ventpay.webhooks.deliverable', []);

    // `webhook.test` az EGYETLEN szándékos kivétel (ADR 0003 §2 step 7,
    // wizard packet 1): a `WebhookProbe` szinkron küldi, közvetlenül egy
    // végpontnak, és sosem megy át az outboxon vagy a `deliverable` listán —
    // a `published_fields` bejegyzése mégis ugyanannak a szerződésnek ad
    // alakot, amit minden más esemény mezőlistája is ad.
    $knownExceptions = ['webhook.test'];

    $stale = array_values(array_diff(array_keys(published_fields()), $deliverable, $knownExceptions));

    expect($stale)->toBe([], 'Rögzített mezőlista olyan eseményre, ami nem megy ki: '.implode(', ', $stale));
});

it('a PRÓZAMEZŐK ki vannak véve a publikált alakból', function () {
    // A listán szereplő `reason` mezők szándékosan ott vannak: a payload
    // hordozza őket, a publikált alak viszont `[not published]`-ként adja ki.
    $published = (new PublishedPayload)->of('billing_document.voided', [
        'billing_document_id' => 'doc-1',
        'reason' => 'amit egy ember beírt',
        'total_minor' => 1_000,
    ]);

    expect($published['reason'])->toBe(PublishedPayload::REDACTED)
        ->and($published['total_minor'])->toBe(1_000);
});

it('ENGEDÉLYEZŐ LISTA: ami nincs az esemény rögzített listáján, az nem megy ki (HUMAN-QUEUE #64)', function () {
    $published = (new PublishedPayload)->of('payment.succeeded', [
        'payment_id' => 'p-1',
        'billing_document_id' => 'doc-1',
        'customer_id' => 'c-1',
        'amount_minor' => 1_000,
        'currency' => 'HUF',
        // Egy új mező, amit senki nem döntött el publikálni.
        'gateway_fee_minor' => 35,
        'internal_note' => 'x',
    ]);

    expect(array_keys($published))->toBe(['payment_id', 'billing_document_id', 'customer_id', 'amount_minor', 'currency']);
});

it('nem publikálható esemény semmit nem visz ki', function () {
    expect((new PublishedPayload)->of('tokens.consumed', ['wallet_id' => 'w', 'amount_minor' => 1]))->toBe([]);
});

/**
 * HUMAN-QUEUE #98 (owner decision, 2026-10-01): `display` is a `/v1` field,
 * not a webhook one.
 *
 * A webhook event has no REQUEST — nobody sent an `Accept-Language` the
 * dispatcher could answer in, and the event may be delivered hours after it
 * was recorded, redelivered after a provider retry, or read by a worker with
 * no notion of a caller's language at all. `display`'s own OpenAPI
 * description says a client must not parse it; a webhook body a consumer app
 * stores and later shows a human is exactly the kind of place that
 * temptation would land hardest, in a language that was never theirs to
 * begin with.
 *
 * NO CODE ENFORCES THIS DIRECTLY, and none needs to: `PublishedPayload` is
 * already an ALLOW list (HUMAN-QUEUE #64), and nothing in
 * `ventpay.webhooks.published_fields` names `display` — so even an event
 * payload that carried one (today, none does: every money field reaching the
 * outbox is a flat `amount_minor`/`currency` pair, never a `Money` object's
 * `toArrayLocalized()`) would have it dropped the same way an
 * un-allowlisted field always is. These two tests are that guarantee, read
 * back from the configuration rather than asserted in prose alone.
 */
it('egyetlen rögzített listán sincs display mező — a webhooknak nincs kérés-nyelve', function () {
    $named = [];

    foreach (published_fields() as $event => $fields) {
        if (in_array('display', $fields, true)) {
            $named[] = $event;
        }
    }

    expect($named)->toBe([], 'A display mezőt rögzítő esemény: '.implode(', ', $named));
});

it('egy display mezőt hordozó payloadot is kiszűr — nem publikált, amíg senki nem vette fel a listára', function () {
    $published = (new PublishedPayload)->of('payment.succeeded', [
        'payment_id' => 'p-1',
        'billing_document_id' => 'doc-1',
        'customer_id' => 'c-1',
        'amount_minor' => 1_000,
        'currency' => 'HUF',
        // Ha valaha egy kibocsátó a Money::toArrayLocalized() alakját adná
        // tovább a payloadba, ez a mező menne ki vele — és marad kint, amíg
        // a `published_fields` nem nevezi meg.
        'display' => 'HUF 1,000',
    ]);

    expect(array_keys($published))->toBe(['payment_id', 'billing_document_id', 'customer_id', 'amount_minor', 'currency']);
});

it('egyetlen rögzített lista sem nevez meg belső könyvelési mezőt', function () {
    $leaks = [];

    foreach (published_fields() as $event => $fields) {
        foreach ($fields as $field) {
            if (PublishedPayload::isInternal($field)) {
                $leaks[] = "{$event}.{$field}";
            }
        }
    }

    expect($leaks)->toBe([], 'Belső mező a publikált listán: '.implode(', ', $leaks));
});

it('listázott mező tömbértéke nem megy ki — beágyazott tartalomról senki nem döntött', function () {
    $published = (new PublishedPayload)->of('payment.succeeded', [
        'payment_id' => 'p-1',
        'billing_document_id' => ['id' => 'doc-1', 'gateway_fee_minor' => 35],
        'customer_id' => null,
        'amount_minor' => 1_000,
        'currency' => 'HUF',
    ]);

    expect($published)->toBe([
        'payment_id' => 'p-1',
        'customer_id' => null,
        'amount_minor' => 1_000,
        'currency' => 'HUF',
    ]);
});

it('a teszt-őr a listán nem szereplő, nem belső mezőre megáll', function () {
    $guard = new RefusesUnrecordedPublishedFields(app(Outbox::class));

    expect(fn () => $guard->record(new OutboxEvent('payment.succeeded', ['payment_id' => 'p', 'gateway_fee_minor' => 35])))
        ->toThrow(LogicException::class, '`gateway_fee_minor`');
});

it('a teszt-őr a listázott mező tömbértékére is megáll — az is szó nélkül esne ki', function () {
    $guard = new RefusesUnrecordedPublishedFields(app(Outbox::class));

    expect(fn () => $guard->record(new OutboxEvent('payment.succeeded', ['payment_id' => ['id' => 'p']])))
        ->toThrow(LogicException::class, 'as an array');
});

it('a teszt-őr a belső mezőt és a nem publikálható eseményt átengedi', function () {
    $recorded = [];
    $inner = new class($recorded) implements Outbox
    {
        /** @param  list<string>  $recorded */
        public function __construct(private array &$recorded) {}

        public function record(OutboxEvent $event): void
        {
            $this->recorded[] = $event->name;
        }

        public function recordOnce(OutboxEvent $event, string $dedupeKey): bool
        {
            $this->recorded[] = $event->name;

            return true;
        }
    };
    $guard = new RefusesUnrecordedPublishedFields($inner);

    $guard->record(new OutboxEvent('billing_document.finalized', ['billing_document_id' => 'd', 'ledger_scope' => 'token_package']));
    $guard->recordOnce(new OutboxEvent('tokens.consumed', ['wallet_id' => 'w', 'anything' => [1]]), 'k');

    expect($recorded)->toBe(['billing_document.finalized', 'tokens.consumed']);
});

it('a kártya lejárata (D1) egyetlen rögzített listán sincs, és ha egy payload hordozná, kiszűrődik', function () {
    // A lejárat a payment_methods táblában él, és a kimenő eseményekbe nem
    // kerül (CLAUDE.md 2. tiltás, D1).
    foreach (published_fields() as $event => $fields) {
        expect(array_intersect($fields, ['exp_month', 'exp_year', 'card_exp_month', 'card_exp_year']))->toBe([], "{$event} publikálná a kártya lejáratát");
    }

    $published = (new PublishedPayload)->of('checkout.completed', [
        'checkout_id' => 'c-1',
        'payment_method_id' => 'pm-1',
        'exp_month' => 12,
        'exp_year' => 2034,
    ]);

    expect(json_encode($published))->not->toContain('exp_month')->not->toContain('2034');
});
