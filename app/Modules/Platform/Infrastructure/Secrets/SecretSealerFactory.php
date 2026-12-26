<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Secrets;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;
use Venture\Crypto\VentureCrypto;
use Venture\Kms\InvalidKeyRing;
use Venture\Kms\KeyRing;

/**
 * Chooses the sealer from the box's configuration (ADR 0014): the real one
 * with the native library and a valid root key ring, the Null sealer — with
 * the reason — otherwise. It never throws: a missing library or a broken ring
 * must not stop the application booting, only the things that need a secret.
 *
 * A ring that is configured but not valid — or a ring with no loadable
 * library — is logged once per process, with nothing of it in the line: that
 * is an operator's mistake worth hearing about, where an unset ring is simply
 * a box with no sealed secrets.
 */
final class SecretSealerFactory
{
    private static bool $warnedAboutRing = false;

    private static bool $warnedAboutLibrary = false;

    /** For tests: the once-per-process warning is process state. */
    public static function forgetWarnings(): void
    {
        self::$warnedAboutRing = false;
        self::$warnedAboutLibrary = false;
    }

    public function make(): SecretSealer
    {
        $crypto = $this->library();

        if ($crypto === null) {
            // A ring was configured and the library is gone (the image lost it, a wrong path, ffi.enable blocking
            // the binding): that is not "a box with no sealed secrets", it is a box that cannot open the ones it has.
            if (self::ringIsConfigured() && ! self::$warnedAboutLibrary) {
                self::$warnedAboutLibrary = true;
                Log::warning('kms.library_unavailable_with_ring: VENTPAY_KMS_KEYS is set but the crypto-core library cannot be loaded (CRYPTO_CORE_LIBRARY, ext-ffi, ffi.enable); no connector secret can be sealed or opened.');
            }

            return new NullSecretSealer(SecretSealer::UNAVAILABLE_LIBRARY);
        }

        $ring = $this->ring();

        return $ring === null
            ? new NullSecretSealer(SecretSealer::UNAVAILABLE_KEY_RING)
            : new VentureKmsSecretSealer($crypto, $ring);
    }

    private static function ringIsConfigured(): bool
    {
        $keys = Config::get('ventpay.kms.keys');

        return is_string($keys) && trim($keys) !== '';
    }

    private function library(): ?VentureCrypto
    {
        $path = Config::get('ventpay.kms.library');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        try {
            return new VentureCrypto($path);
        } catch (Throwable) {
            // FFI not allowed here (ffi.enable), the extension missing, or a file that is no library.
            return null;
        }
    }

    private function ring(): ?KeyRing
    {
        $keys = Config::get('ventpay.kms.keys');
        $active = Config::get('ventpay.kms.active_kid');

        if (! is_string($keys) || trim($keys) === '') {
            return null;
        }

        try {
            return KeyRing::parse($keys, is_string($active) ? $active : '');
        } catch (InvalidKeyRing) {
            if (! self::$warnedAboutRing) {
                self::$warnedAboutRing = true;
                Log::warning('kms.key_ring_invalid: VENTPAY_KMS_KEYS / VENTPAY_KMS_ACTIVE_KID do not make a usable key ring; no connector secret can be sealed or opened.');
            }

            return null;
        }
    }
}
