<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A kimenő webhook-kliens két beállítása teherhordó, és egyik sem látszik.
 *
 * A DNS-rebind elleni védelem valójában NEM a címellenőrzés — az egy TOCTOU
 * ablakot hagy —, hanem a tanúsítvány-ellenőrzés: ahhoz, hogy egy átirányított
 * vagy átnevezett belső cél bármit visszaadjon, érvényes, publikusan megbízható
 * tanúsítványt kellene felmutatnia a támadó saját hosztnevére. Egy
 * `withoutVerifying()` bárhol ezen az úton csendben megnyitja az egészet.
 *
 * Az átirányítás-tiltás ugyanígy: a `https` kényszer — a séma-ellenőrzés és a
 * DB CHECK is — csak az ELSŐ ugrásra vonatkozik.
 *
 * Mindkettő olyan, aminek a törlésével a tesztkészlet zöld maradt, amíg nem
 * lett rá teszt. Ez a szerződéses őr azért van, mert a beállítás hiánya nem
 * hibát okoz, hanem csendet.
 */
it('a webhook-kliens nem kapcsolja ki a tanúsítvány-ellenőrzést', function () {
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules/Webhooks'))->name('*.php');

    foreach ($finder as $file) {
        foreach (['withoutVerifying(', "'verify' => false", 'verify" => false'] as $needle) {
            if (str_contains($file->getContents(), $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a webhook-kézbesítés nem követ átirányítást', function () {
    $sender = (string) file_get_contents(
        base_path('app/Modules/Webhooks/Infrastructure/HttpWebhookSender.php')
    );

    expect($sender)->toContain('->withoutRedirecting()');

    // És nem kapcsolja vissza máshol.
    expect($sender)->not->toContain('withRedirecting');
    expect($sender)->not->toContain("'allow_redirects'");
});
