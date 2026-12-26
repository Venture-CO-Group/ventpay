<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * M7.8a, P1 (ADR 0014; venture-security): no raw libsodium or OpenSSL
 * primitive anywhere in the application. Every cryptographic primitive comes
 * from venture/crypto-core through venture/kms — a second engine next to the
 * family's one host is "own crypto" (CLAUDE.md 4.8 and the platform rule).
 * Hashing (hash, hash_hmac, hash_equals) and the CSPRNG (random_bytes) are the
 * language's own and stay allowed.
 */
const RAW_CRYPTO_CALL = '/\b(sodium_crypto_\w+|openssl_(encrypt|decrypt|sign|verify|seal|open|pkey_\w+|private_\w+|public_\w+|digest|random_pseudo_bytes))\s*\(/i';

/** @return list<string> */
function raw_crypto_offenders(string $directory): array
{
    $offenders = [];

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        if (preg_match_all(RAW_CRYPTO_CALL, $file->getContents(), $matches) > 0) {
            $offenders[] = $file->getRelativePathname().': '.implode(', ', array_unique($matches[1]));
        }
    }

    return $offenders;
}

it('calls no raw libsodium or OpenSSL primitive anywhere under app/', function () {
    expect(raw_crypto_offenders(base_path('app')))->toBe([]);
});

it('the scanner catches what it exists to catch (a guard of the guard)', function () {
    $dir = sys_get_temp_dir().'/ventpay-raw-crypto-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Bad.php', "<?php\n\$c = sodium_crypto_secretbox(\$m, \$n, \$k);\n\$d = openssl_encrypt(\$m, 'aes-256-gcm', \$k);\n");
    file_put_contents($dir.'/Fine.php', "<?php\n\$h = hash_hmac('sha256', \$m, \$k);\n\$r = random_bytes(32);\n");

    try {
        expect(raw_crypto_offenders($dir))->toBe(['Bad.php: sodium_crypto_secretbox, openssl_encrypt']);
    } finally {
        unlink($dir.'/Bad.php');
        unlink($dir.'/Fine.php');
        rmdir($dir);
    }
});

it('the tree has PHP to scan (the pattern is not vacuously green)', function () {
    expect(iterator_count((new Finder)->files()->in(base_path('app'))->name('*.php')))->toBeGreaterThan(100);
});
