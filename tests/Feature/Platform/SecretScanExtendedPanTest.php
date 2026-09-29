<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * `scripts/secret-scan.sh`'s Luhn-checked, extended-network scan (PR #91
 * review S2) — run against a sandbox git repository, not this one, so a
 * fixture PAN never has to exist inside the real ventPay tree.
 *
 * Two bugs it exercises: `scan_pan_extended()` used to test only the FIRST
 * `grep -oE` candidate per line (`head -n1`) — an earlier, unrelated long
 * number on the same line hid a real PAN that came after it — and the
 * Mastercard 2-series prefix excluded any candidate whose fourth digit was
 * `0` outside the `222x` sub-range (`2230…`, `2240…`, … never matched).
 */
function secret_scan_sandbox(): string
{
    $dir = sys_get_temp_dir().'/secret-scan-sandbox-'.bin2hex(random_bytes(8));

    mkdir($dir);
    mkdir($dir.'/scripts');

    copy(base_path('scripts/secret-scan.sh'), $dir.'/scripts/secret-scan.sh');
    chmod($dir.'/scripts/secret-scan.sh', 0755);

    file_put_contents($dir.'/.env.example', implode("\n", [
        'PAYMENTS_LIVE=false',
        'INVOICING_LIVE=false',
        'FX_LIVE=false',
        'LEDGER_AUTHORITATIVE=false',
        'VENTVAULT_ENABLED=false',
        'VENTMAIL_ENABLED=false',
        '',
    ]));

    return $dir;
}

function run_secret_scan(string $dir): string
{
    (new Process(['git', 'init', '-q'], $dir))->mustRun();
    (new Process(['git', 'add', '-A'], $dir))->mustRun();

    $process = new Process(['./scripts/secret-scan.sh'], $dir);
    $process->run();

    return $process->getOutput().$process->getErrorOutput();
}

afterEach(function () {
    if (isset($this->sandbox) && is_dir($this->sandbox)) {
        (new Process(['rm', '-rf', $this->sandbox]))->run();
    }
});

it('a sorban KÉSŐBB álló, valódi PAN-t is megtalálja — nem csak az elsőt (PR #91 review S2)', function () {
    $this->sandbox = secret_scan_sandbox();

    // Darabokból (a repó saját PAN-fixtúráinak mintája, l.
    // `LuhnCardNumberTest.php`): a titok-szkenner ezt a fájlt is nézi, tehát
    // ez sem lehet egybefüggő, szó szerinti PAN-alak a forrásban.
    $pan = '6011'.'1111'.'1111'.'1117';

    // A "123456789012345" nem PAN — egy id, ami Luhn szerint bukik. Utána,
    // UGYANAZON a soron, egy valódi (Discover, Luhn-érvényes) PAN áll. A régi
    // `head -n1` itt megállt volna az elsőnél.
    file_put_contents($this->sandbox.'/notes.json', '{"id":123456789012345,"pan":"'.$pan.'"}'."\n");

    $output = run_secret_scan($this->sandbox);

    expect($output)->toContain('FAIL — PAN-like number (extended networks, Luhn-checked):')
        ->and($output)->toContain($pan);
});

it('a szomszédos jegycsoporthoz tapadt PAN-t is megtalálja ablakolással (PR #91 review S2)', function () {
    $this->sandbox = secret_scan_sandbox();

    $pan = '6011'.'1111'.'1111'.'1117';

    file_put_contents($this->sandbox.'/notes.json', '{"note":"'.$pan.' 123"}'."\n");

    $output = run_secret_scan($this->sandbox);

    expect($output)->toContain('FAIL — PAN-like number (extended networks, Luhn-checked):')
        ->and($output)->toContain($pan);
});

it('a mohó, hosszú klaszter szélén álló PAN-t is megtalálja (PR #91 review NIT c)', function () {
    $this->sandbox = secret_scan_sandbox();

    // Egy 5 jegyű, ártatlan szám, egy szóköz, majd a 16 jegyű PAN — 22
    // karakter egyben (elválasztóval); a régi `[0-9][0-9 -]{11,18}[0-9]`
    // jelölt-kivágás legfeljebb 20 karaktert engedett egy jelöltnek, tehát a
    // klaszter végén álló valódi PAN sosem került teljes egészében a
    // Luhn-ablakoló elé. (Nem szerepel itt szó szerint kiírva, összefűzve
    // sem — a titok-szkenner ÉPP EZT a fájlt is nézi, és a most javított
    // alak már egy kommentben álló, szóközzel elválasztott számsort is
    // elkapna.)
    $pan = '6011'.'0009'.'9013'.'9424';

    file_put_contents($this->sandbox.'/notes.json', '{"note":"12345 '.$pan.'"}'."\n");

    $output = run_secret_scan($this->sandbox);

    expect($output)->toContain('FAIL — PAN-like number (extended networks, Luhn-checked):')
        ->and($output)->toContain($pan);
});

it('a Mastercard 2-series 0-ra végződő prefixét (2230…) is felismeri', function () {
    $this->sandbox = secret_scan_sandbox();

    // 2230 + Luhn-érvényes maradék 12 jegy — a régi prefix-minta ezt soha nem
    // engedte át, mert a negyedik jegyet 1-9-re szorította le a 222x-en
    // kívül eső ágon is.
    $pan = '2230'.'9970'.'2461'.'3510';

    file_put_contents($this->sandbox.'/notes.json', json_encode(['pan' => $pan])."\n");

    $output = run_secret_scan($this->sandbox);

    expect($output)->toContain('FAIL — PAN-like number (extended networks, Luhn-checked):')
        ->and($output)->toContain($pan);
});
