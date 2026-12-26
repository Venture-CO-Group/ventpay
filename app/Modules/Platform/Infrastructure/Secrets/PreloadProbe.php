<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Secrets;

use Symfony\Component\Process\Process;

/**
 * The php-fpm half of "can this deployment use FFI" (ADR 0014), which the CLI cannot show: `ffi.enable=preload` lets
 * FFI run in a CLI process but, in php-fpm, only inside preloaded code. So the settings php-fpm reads are checked, and
 * a child PHP preloads exactly the configured file and must find crypto-core's binding class declared.
 *
 * The ini values are passed in (the caller reads them the way php-fpm's ini is read), so every branch can be run.
 */
final class PreloadProbe
{
    /** @return string|null null when php-fpm can reach the binding, otherwise the reason */
    public function problem(string $ffiEnable, string $preloadFile, string $opcacheEnable): ?string
    {
        $ffi = strtolower(trim($ffiEnable));

        if (in_array($ffi, ['', '0', 'false', 'off', 'no'], true)) {
            return "ffi.enable is '{$ffi}': php-fpm cannot use the crypto-core binding. Set ffi.enable=preload.";
        }

        if ($preloadFile === '' || ! is_file($preloadFile)) {
            return 'opcache.preload is not set to a readable file: with ffi.enable=preload php-fpm would refuse the crypto-core binding and bind the Null sealer.';
        }

        // Preloading is an opcache feature: with opcache off for php-fpm the preload file is never run.
        if (! in_array(strtolower(trim($opcacheEnable)), ['1', 'on', 'true', 'yes'], true)) {
            return 'opcache.enable is off: php-fpm would never run opcache.preload, so the crypto-core binding would not be loaded and the Null sealer would be bound.';
        }

        $user = function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $child = new Process([
            PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.preload='.$preloadFile,
            ...($user === '' ? [] : ['-d', 'opcache.preload_user='.$user]),
            '-r', 'exit(class_exists("Venture\\Crypto\\VentureCrypto", false) ? 0 : 3);',
        ], timeout: 30);
        $child->run();

        return $child->isSuccessful()
            ? null
            : 'opcache.preload does not load the crypto-core binding (a PHP that preloads '.basename($preloadFile).' does not have Venture\\Crypto\\VentureCrypto): php-fpm would bind the Null sealer.';
    }
}
