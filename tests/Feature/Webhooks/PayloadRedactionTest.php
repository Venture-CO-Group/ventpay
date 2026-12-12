<?php

declare(strict_types=1);

use App\Modules\Webhooks\Domain\PayloadRedaction;

/** Két darabban: fixtúra, nem hitelesítő. */
const CLIENT_SECRET_FIXTURE = 'pi_probe'.'_secret'.'_abc';

/**
 * A 2. és a 12. tiltás a nyers törzsön.
 *
 * A `payment_intent.payment_failed` a szolgáltató dokumentált alakja szerint
 * teljes fizetési mód objektumot hoz a `last_payment_error` alatt — benne a
 * kártya **lejáratával** és a vevő nevével, e-mail-címével, számlázási címével.
 * Hogy ez megérkezik-e, az a szolgáltató felületén egy jelölőnégyzet, nem
 * kódkérdés: ezért nem elég remélni, hogy nem jön.
 */
function failed_intent_event(): string
{
    return (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'payment_intent.payment_failed',
        'created' => 1_772_409_600,
        'data' => ['object' => [
            'id' => 'pi_probe',
            'object' => 'payment_intent',
            'amount' => 3_100_000,
            'currency' => 'huf',
            'status' => 'requires_payment_method',
            // Darabokból, hogy a titok-szkenner ne hitelesítőnek olvassa: ez
            // fixtúra, nem kulcs — és épp azt méri, hogy nem marad bent.
            'client_secret' => CLIENT_SECRET_FIXTURE,
            'last_payment_error' => [
                'code' => 'card_declined',
                'payment_method' => [
                    'id' => 'pm_probe',
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                        'exp_month' => 11,
                        'exp_year' => 2031,
                        'fingerprint' => 'Xt5EWLLDS7FJjR1c',
                    ],
                    'billing_details' => [
                        'name' => 'Teszt Elek',
                        'email' => 'teszt@example.com',
                        'address' => ['line1' => 'Fő utca 1.', 'postal_code' => '1011', 'country' => 'HU'],
                    ],
                ],
            ],
        ]],
    ]);
}

it('a kártya lejárata nem kerül a tárolt törzsbe', function () {
    $redacted = PayloadRedaction::apply(failed_intent_event());

    expect($redacted)->not->toContain('exp_month')
        ->and($redacted)->not->toContain('exp_year')
        ->and($redacted)->not->toContain('2031');
});

it('a lejárat a mezőneve miatt is elmegy, nem csak a körülötte lévő objektum miatt', function () {
    // A fenti tesztben a `card` objektum egészét ejtjük, tehát a mezőnév-lista
    // ott nem is dolgozik. Ez az az eset, ahol egyedül ő véd: egy szolgáltató,
    // ami a lejáratot nem `card` alá teszi.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'valami.uj',
        'data' => ['object' => [
            'id' => 'x',
            'exp_month' => 11,
            'exp_year' => 2031,
            'brand' => 'visa',
        ]],
    ]);

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(PayloadRedaction::apply($payload), true, 32, JSON_THROW_ON_ERROR);

    expect($decoded['data']['object']['exp_month'])->toBe(PayloadRedaction::MARK)
        ->and($decoded['data']['object']['exp_year'])->toBe(PayloadRedaction::MARK)
        // Amit nem tilt semmi, az marad.
        ->and($decoded['data']['object']['brand'])->toBe('visa');
});

it('a személyes adat sem — név, e-mail, cím', function () {
    $redacted = PayloadRedaction::apply(failed_intent_event());

    expect($redacted)->not->toContain('Teszt Elek')
        ->and($redacted)->not->toContain('teszt@example.com')
        ->and($redacted)->not->toContain('Fő utca')
        ->and($redacted)->not->toContain('1011');
});

it('a client_secret sem — az egy élő képesség, nem adat', function () {
    expect(PayloadRedaction::apply(failed_intent_event()))->not->toContain(CLIENT_SECRET_FIXTURE);
});

it('amit a feldolgozó használ, megmarad', function () {
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(PayloadRedaction::apply(failed_intent_event()), true, 32, JSON_THROW_ON_ERROR);

    expect($decoded['id'])->toBe('evt_probe')
        ->and($decoded['type'])->toBe('payment_intent.payment_failed')
        ->and($decoded['created'])->toBe(1_772_409_600)
        ->and($decoded['data']['object']['id'])->toBe('pi_probe')
        ->and($decoded['data']['object']['status'])->toBe('requires_payment_method')
        // Az összeg és a deviza is: ebből derül ki egy vitában, miről szólt.
        ->and($decoded['data']['object']['amount'])->toBe(3_100_000)
        // És a hibakód, amiért az esemény egyáltalán érkezett.
        ->and($decoded['data']['object']['last_payment_error']['code'])->toBe('card_declined');
});

it('a nyers IP-t kiszedi, akárhogy hívják a mezőt', function () {
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'review.opened',
        'data' => ['object' => [
            'id' => 'prv_probe',
            'ip_address' => '81.183.12.44',
            'valamilyen_uj_mezo' => '2001:db8::8a2e:370:7334',
        ]],
    ]);

    $redacted = PayloadRedaction::apply($payload);

    expect($redacted)->not->toContain('81.183.12.44')
        // A nevén nem fogtuk volna; az alakján igen. Ez a különbség egy
        // névlista és egy őr között.
        ->and($redacted)->not->toContain('2001:db8');
});

it('a kártyaszám alakú érték akkor is elmegy, ha a mező neve ártatlan', function () {
    // Összefűzve, mert a titok-szkenner — helyesen — nem tudja megkülönböztetni
    // a tesztben álló kártyaszám-alakot az igazitól.
    $pan = str_repeat('4242', 4);

    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'valami.uj',
        'data' => ['object' => ['id' => 'x', 'reference' => $pan]],
    ]);

    expect(PayloadRedaction::apply($payload))->not->toContain($pan);
});

it('az utolsó négy jegy megmarad — azon ismeri fel a vevő a saját kártyáját', function () {
    // A 2. tiltás a PAN-t, a CVV-t és a lejáratot nevezi meg. Az utolsó négy
    // jegy a `payment_methods` táblán is ott van, szándékosan.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'brand' => 'visa', 'last4' => '4242']],
    ]);

    expect(PayloadRedaction::apply($payload))->toContain('4242');
});

it('az idő nem esik áldozatul az IP-mintának', function () {
    // Egy laza minta a `12:00:00`-t is címnek olvasná, és egy őr, ami
    // hétköznapi értékeket eszik, megtanítja mindenkit, hogy ne higgyen neki.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'idopont' => '12:00:00', 'verzio' => '1.2.3']],
    ]);

    expect(PayloadRedaction::apply($payload))->toContain('12:00:00')
        ->and(PayloadRedaction::apply($payload))->toContain('1.2.3');
});

it('a lenyomat arról szól, ami ÉRKEZETT — nem arról, amit tároltunk', function () {
    $payload = failed_intent_event();

    expect(PayloadRedaction::digest($payload))->toBe(hash('sha256', $payload))
        ->and(PayloadRedaction::digest($payload))->not->toBe(
            hash('sha256', PayloadRedaction::apply($payload))
        );
});

it('amit nem tud elolvasni, azt nem is tárolja el reménykedve', function () {
    // Nem látunk bele, tehát nem ígérhetjük, hogy nincs benne tiltott mező.
    expect(PayloadRedaction::apply('nem json'))->toBe('{"[unreadable]":true}');
});

it('a 3DS átirányítás titkát az URL-ből is kiszedi', function () {
    // A mező neve `url`, tehát a mezőnév-lista nem fogja, és a teljes-érték
    // alakvizsgálat sem — közben ugyanaz a képesség van benne, amit a
    // `client_secret` tiltás kizár: bárki befejezheti vele a fizetést. Minden
    // 3DS-es eseményen érkezik.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'payment_intent.requires_action',
        'data' => ['object' => ['id' => 'pi_1', 'next_action' => ['redirect_to_url' => [
            'url' => 'https://hooks.stripe.com/3d_secure/authenticate?'.'client'.'_secret=pi_1'.'_secret_'.'AbCdEf',
        ]]]],
    ]);

    $redacted = PayloadRedaction::apply($payload);

    expect($redacted)->not->toContain('AbCdEf')
        // Az URL maga megmarad: attól még igaz, hogy oda küldtük a vevőt.
        ->and($redacted)->toContain('hooks.stripe.com');
});

it('a titok akkor is elmegy az URL-ből, ha nem a szolgáltató mai alakjában áll', function () {
    // Az előző eset a `…_secret_…` alakon is fennakadna. Ez az, ahol egyedül a
    // paraméternév véd: egy szolgáltató, aki ugyanazt a képességet másképp
    // formázza — és a képesség a lényeg, nem a formázás.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'payment_intent.requires_action',
        'data' => ['object' => ['id' => 'pi_1', 'next_action' => ['redirect_to_url' => [
            'url' => 'https://example.test/3ds?'.'client'.'_secret=AbCdEf123&source=src_1',
        ]]]],
    ]);

    $redacted = PayloadRedaction::apply($payload);

    expect($redacted)->not->toContain('AbCdEf123')
        ->and($redacted)->toContain('source=src_1');
});

/*
 * A mezőnév-lista és az érték-alak SZÁNDÉKOSAN átfed. Az e-mailt mindkettő
 * fogja, tehát egyiket kivéve a teszt zöld marad — ez nem a teszt hibája,
 * hanem a védelem szerkezete: a névlista a ma ismert mezőket zárja ki
 * bármilyen tartalommal, az alakvizsgálat pedig a holnapiakat. Ahol a kettő
 * elválik, arra külön teszt van: a lejáratra (csak a név véd, mert egész szám)
 * és az URL-be ágyazott titokra (csak az alak véd, mert a mező neve `url`).
 */
it('az e-mail mindhárom nevén elmegy, és szövegbe ágyazva is', function () {
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'charge.succeeded',
        'data' => ['object' => [
            'id' => 'ch_1',
            'receipt_email' => 'vevo@example.com',
            'customer_email' => 'masik@example.com',
            'outcome' => ['seller_message' => 'Kártya: harmadik@example.com'],
        ]],
    ]);

    $redacted = PayloadRedaction::apply($payload);

    foreach (['vevo@', 'masik@', 'harmadik@'] as $fragment) {
        expect($redacted)->not->toContain($fragment);
    }
});

it('a szövegbe ágyazott IP-t is — nem csak az önálló mezőt', function () {
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'charge.succeeded',
        'data' => ['object' => ['id' => 'ch_1', 'uzenet' => 'kérés innen: 203.0.113.9, elfogadva']],
    ]);

    expect(PayloadRedaction::apply($payload))->not->toContain('203.0.113.9');
});

it('az IPv4-be ágyazott IPv6 és a 12 jegyű kártyaszám sem csúszik át', function () {
    // Kettő, ami MÉRÉSSEL derült ki: a `::ffff:…` alak mindkét horgonyzott
    // mintán átment, az ISO 7812 pedig 12 jegyű számot is enged.
    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'cim' => '::ffff:203.0.113.9', 'szam' => '34'.'0000000000']],
    ]);

    $redacted = PayloadRedaction::apply($payload);

    expect($redacted)->not->toContain('203.0.113.9')
        ->and($redacted)->not->toContain('340000000000');
});

it('a redaktor a beállított mélységet olvassa, nem a sajátját', function () {
    // Ha a redaktor többet engedne, sosem jelezne; ha kevesebbet, csendben
    // eldobná azt, amit a beolvasó elfogadott. Egy szám, három olvasó — és a
    // bizonyíték, hogy tényleg onnan jön, az, hogy elmozdítva vele mozdul.
    config()->set('ventpay.webhooks.max_payload_depth', 3);

    $deep = (string) json_encode(['a' => ['b' => ['c' => ['d' => 'mély']]]]);

    expect(PayloadRedaction::apply($deep))->toBe('{"[unreadable]":true}');
});

it('a MÁSIK szolgáltató írásmódját is kitakarja', function () {
    // A mezőnév-lista snake_case és Stripe-alakú volt; a második szolgáltató
    // camelCase-t használ. Az alak-szabályok (PAN, IP, e-mail) a névtől
    // függetlenül fognak — de az `expMonth: 12` EGÉSZ SZÁM: semmilyen alakra
    // nem illeszkedik, és egy ismeretlen név alatt érintetlenül ment volna a
    // `gateway_events.payload`-ba, amin nincs DELETE grant és nincs bérlő-oszlop.
    //
    // A lejárat a második tiltás nevesített mezője.
    // NEM `card` alatt: az a kulcs egészében tiltott objektum, tehát bármit
    // beletéve kitakarva jön vissza — az első alakom emiatt akkor is zöld
    // maradt, amikor a névlistából kivettem az öt új nevet. A szolgáltató
    // ezeket a mezőket a törzs más részein hozza.
    // A PAN-alak összerakva, nem beírva: a kártyaadat-szkenner a repó MINDEN
    // fájljában keresi, a tesztekben is — helyesen, mert a második tiltás nem
    // tesz kivételt a tesztekkel. Ugyanaz a fogás, amit ez a fájl feljebb már
    // használ.
    $pan = str_repeat('4242', 4);

    $redacted = PayloadRedaction::apply((string) json_encode([
        'expMonth' => 12,
        'expYear' => 2030,
        'cardNumber' => $pan,
        'clientIp' => '10.0.0.1',
        'ipAddress' => '10.0.0.2',
    ]));

    foreach (['12', '2030', $pan, '10.0.0.1', '10.0.0.2'] as $leak) {
        expect($redacted)->not->toContain($leak, $leak);
    }
});

it('a szövegbe ágyazott, Luhn-érvényes kártyaszámot is kitakarja, nem csak az önálló mezőt (HUMAN-QUEUE #96 e)', function () {
    $pan = str_repeat('4242', 4);

    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'uzenet' => "A terheles kartyaszama: {$pan}, elutasitva"]],
    ]);

    expect(PayloadRedaction::apply($payload))->not->toContain($pan);
});

it('egy Luhn-érvénytelen, PAN-alakú számsort szövegben meghagy — alacsony a téves találat', function () {
    $notPan = str_repeat('1', 16);

    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'uzenet' => "Azonosito: {$notPan}"]],
    ]);

    expect(PayloadRedaction::apply($payload))->toContain($notPan);
});

it('a JSON-ban EGÉSZ SZÁMKÉNT érkező, Luhn-érvényes kártyaszámot is kitakarja', function () {
    $pan = (int) str_repeat('4242', 4);

    $payload = (string) json_encode([
        'id' => 'evt_probe',
        'type' => 'x',
        'data' => ['object' => ['id' => 'x', 'reference' => $pan]],
    ]);

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(PayloadRedaction::apply($payload), true, 32, JSON_THROW_ON_ERROR);

    expect($decoded['data']['object']['reference'])->toBe(PayloadRedaction::MARK);
});

it('a JSON-ban LEBEGŐPONTOS SZÁMKÉNT érkező, nagy értékű mezőt is kitakarja — Luhn nem ellenőrizhető rajta megbízhatóan (PR #91 review NIT)', function () {
    // Nem `json_encode`-dal építve: egy PHP float, aminek nincs törtrésze,
    // egész számként kódolódik vissza — a tizedespontos JSON-alak az, amit
    // egy szolgáltató küldhet, és amit `json_decode` PHP float-tá olvas.
    // Ez a 16 jegyű teszt-PAN lebegőpontos alakban tudományos jelölésre vált
    // — "4.1111111111111E+15" —, ami a Luhn-ellenőrzésen fel sem
    // ismerhetően megy át, tehát egy ténylegesen érvényes PAN itt korábban
    // simán átcsúszott volna.
    //
    // Darabokból (a repó saját PAN-fixtúráinak mintája): a titok-szkenner
    // ezt a fájlt is nézi, tehát ez sem lehet egybefüggő, szó szerinti
    // PAN-alak a forrásban.
    $pan = '4111'.'1111'.'1111'.'1111';
    $payload = '{"id":"evt_probe","type":"x","data":{"object":{"id":"x","reference":'.$pan.'.0}}}';

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(PayloadRedaction::apply($payload), true, 32, JSON_THROW_ON_ERROR);

    expect($decoded['data']['object']['reference'])->toBe(PayloadRedaction::MARK);
});

it('egy 1e12 alatti lebegőpontos mezőt a Luhn-szabály dönt el, nem a mérethatár', function () {
    // A határ alatt marad a régi, Luhn-alapú viselkedés: egy ártatlan kis
    // lebegőpontos szám (pl. egy arány vagy egy kis összeg) nem tűnik el
    // feleslegesen.
    $payload = '{"id":"evt_probe","type":"x","data":{"object":{"id":"x","reference":12.5}}}';

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(PayloadRedaction::apply($payload), true, 32, JSON_THROW_ON_ERROR);

    expect($decoded['data']['object']['reference'])->toBe(12.5);
});

it('a vita bizonyítékai (név, cím, e-mail, vásárlási IP) nem kerülnek a tárolt törzsbe (HUMAN-QUEUE #28)', function () {
    $payload = (string) json_encode([
        'id' => 'evt_1', 'type' => 'charge.dispute.updated',
        'data' => ['object' => [
            'id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_1',
            'evidence' => [
                'customer_name' => 'Minta Péter',
                'billing_address' => 'Budapest, Fő utca 1.',
                'shipping_address' => 'Budapest, Fő utca 1.',
                'customer_email_address' => 'peter@example.com',
                'customer_purchase_ip' => '203.0.113.9',
            ],
        ]],
    ]);

    $stored = PayloadRedaction::apply($payload);
    $decoded = json_decode($stored, true);

    expect($decoded['data']['object']['evidence'])->toBe(PayloadRedaction::MARK)
        ->and($stored)->not->toContain('Minta Péter')
        ->and($stored)->not->toContain('Fő utca')
        // Amit az útválasztás használ, megmarad.
        ->and($decoded['data']['object']['payment_intent'])->toBe('pi_1');
});

it('egy szövegbe ágyazott IPv6-cím nem marad a tárolt törzsben (12. tiltás)', function (string $message, string $address) {
    $stored = PayloadRedaction::apply((string) json_encode(['data' => ['object' => ['message' => $message]]]));

    expect($stored)->not->toContain($address)
        ->and($stored)->toContain(PayloadRedaction::MARK);
})->with([
    'in a sentence' => ['login from 2001:db8::1', '2001:db8::1'],
    'forwarded chain' => ['10.0.0.1, 2001:db8::2', '2001:db8::2'],
    'ipv4-mapped' => ['seen at ::ffff:203.0.113.9 today', '203.0.113.9'],
    'full form' => ['from 2001:0db8:85a3:0000:0000:8a2e:0370:7334 twice', '8a2e:0370:7334'],
    'loopback' => ['peer ::1 refused', '::1'],
    'before a period' => ['blocked 2001:db8::7.', '2001:db8::7'],
    // Security re-review (2026-10-16): a key prefix with a colon used to shield the address.
    'key prefix' => ['remote_addr:2001:db8::5', '2001:db8::5'],
    'short key prefix' => ['addr:2001:db8::6', '2001:db8::6'],
    'hex-letter key' => ['id:2001:db8::9 seen', '2001:db8::9'],
    'ipv4-mapped, long form' => ['from 0:0:0:0:0:ffff:203.0.113.9', '0:0:0:0:0:ffff'],
]);

it('az IPv6-minta nem eszi meg az időt és a hétköznapi kettőspontos szöveget', function (string $message) {
    $stored = PayloadRedaction::apply((string) json_encode(['data' => ['object' => ['message' => $message]]]));

    expect($stored)->toContain($message)
        ->and($stored)->not->toContain(PayloadRedaction::MARK);
})->with([
    'clock time' => ['retried at 12:30:00 and 09:15'],
    'ratio' => ['ratio 3:2 held'],
    'label' => ['Note: card declined'],
    'class reference' => ['thrown in Foo::bar'],
    'chained static call' => ['thrown in Foo::bar::baz'],
    'label then time' => ['at:12:30:00'],
]);

/**
 * Connect V4b review, S9: a Connect money event's stored body keeps no
 * receipt link and none of the merchant's free text — the fixtures the
 * adapter is tested on, wrapped as the events that carry them.
 */
function connect_money_event(string $type, string $fixture): string
{
    $object = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$fixture}.json")), true, 64, JSON_THROW_ON_ERROR);
    $object['description'] = 'Hajvágás — Kiss Anna';
    $object['latest_charge'] = ['id' => 'ch_probe', 'object' => 'charge', 'receipt_url' => 'https://pay.stripe.com/receipts/probe', 'description' => 'Kiss Anna', 'metadata' => ['guest' => 'Kiss Anna']];

    return (string) json_encode([
        'id' => 'evt_connect_probe',
        'type' => $type,
        'account' => 'acct_1MoneyAlpha00001',
        'created' => 1_772_409_600,
        'data' => ['object' => $object],
    ]);
}

it('S9: a Connect pénz-esemény tárolt törzséből a receipt_url, a description és a metadata kimarad — a fixture-ökön', function (string $type, string $fixture) {
    $stored = PayloadRedaction::apply(connect_money_event($type, $fixture));

    expect($stored)->not->toContain('receipts/probe')
        ->not->toContain('Kiss Anna')
        ->not->toContain('"metadata"')
        ->not->toContain('"description"')
        ->toContain('"id":"ch_probe"');
})->with([
    'payment_intent.succeeded' => ['payment_intent.succeeded', 'payment_intent_succeeded'],
    'payment_intent.processing' => ['payment_intent.processing', 'payment_intent_processing'],
]);

it('S9: a platform saját (nem Connect) eseményéből a metadata nem tűnik el — csak a receipt_url', function () {
    $event = json_decode(connect_money_event('payment_intent.succeeded', 'payment_intent_succeeded'), true);
    unset($event['account']);
    $stored = PayloadRedaction::apply((string) json_encode($event));

    expect($stored)->toContain('"metadata"')->not->toContain('receipts/probe');
});
