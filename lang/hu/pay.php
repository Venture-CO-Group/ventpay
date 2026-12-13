<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — fizetés',
    'button' => 'Fizetés: :amount',
    'test_mode' => 'Teszt mód: valódi pénz nem mozdul.',
    'mandate_heading' => 'A kártya mentése',
    'mandate_accept' => 'Hozzájárulok, hogy :merchant a fent leírtak szerint később megterhelje ezt a kártyát.',
    'mandate_checkout' => 'Hozzájárulok, hogy :merchant elmentse ezt a kártyát, és később a következőkre terhelje: :purposes, terhelésenként legfeljebb :cap összegig, :per_day, az előző oldalon teljes egészében mutatott kártyamentési feltételek (:version verzió) szerint.',
    'mandate_daily_limit' => 'naponta legfeljebb :count terhelés|naponta legfeljebb :count terhelés',
    'purposes' => [
        'deposit' => 'Foglaló',
        'balance' => 'Hátralék',
        'full' => 'Teljes összeg',
        'pass' => 'Bérlet',
    ],
    'states' => [
        'paid' => 'Ezt a fizetést már teljesítették. Köszönjük.',
        'processing' => 'Erre a linkre egy fizetés feldolgozás alatt áll. Kérjük, ne fizessen újra.',
        'expired' => 'Ez a fizetési link lejárt. Kérjen újat a szolgáltatótól.',
        'revoked' => 'Ez a fizetési link már nem érvényes. Kérjen újat a szolgáltatótól.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'A fizetési link elhasználódott', 'body' => 'Ez a link már annyi fizetési oldalt nyitott, amennyit nyithat. Kérjen új linket a szolgáltatótól.'],
        'done' => ['title' => 'Fizetés fogadva', 'body' => 'Köszönjük. Az oldalt bezárhatja.'],
        'canceled' => ['title' => 'A fizetés nem fejeződött be', 'body' => 'Terhelés nem történt. A fizetéshez nyissa meg újra a kapott linket.'],
        'unavailable' => ['title' => 'A fizetés most nem indítható', 'body' => 'Terhelés nem történt. Kérjük, próbálja újra néhány perc múlva.'],
        'challenge' => ['title' => 'Megerősítés a bankjánál', 'body' => 'A bankja meg szeretné erősíteni ezt a fizetést. Még semmi sem került terhelésre. A folytatással elvégezheti az ellenőrzést.', 'button' => 'Tovább a bank ellenőrzéséhez'],
        'not_found' => ['title' => 'A fizetési link nem található', 'body' => 'Ellenőrizze a linket, vagy kérjen újat a szolgáltatótól.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Fizetés mentett kártyával',
    'cards_intro' => 'Használja a nálunk mentett kártyáját. :merchant csak akkor kapja meg, ha alább hozzájárul.',
    'card_label' => ':brand, :last4-re végződő, lejár: :expiry',
    'card_label_no_expiry' => ':brand, :last4-re végződő',
    'card_button' => 'Fizetés: :amount ezzel a kártyával',
    'card_accept' => 'Hozzájárulok, hogy :merchant a fent leírt kártyamentési feltételek szerint később megterhelje ezt a kártyát.',
    'card_errors' => [
        'mandate_not_accepted' => 'Fizetés előtt jelölje be a jelölőnégyzetet a feltételek elfogadásához.',
        'card_not_available' => 'Ez a kártya nem használható ehhez a fizetéshez. Válasszon másikat.',
        'card_declined' => 'A kártyát elutasították. Semmi nem lett terhelve. Próbáljon másik kártyát.',
    ],
];
