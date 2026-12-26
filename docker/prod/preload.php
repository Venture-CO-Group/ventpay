<?php

declare(strict_types=1);

// ADR 0014: with ffi.enable=preload, PHP-FPM allows the FFI API only in preloaded code, so crypto-core's binding is
// preloaded here, and nothing else. Without it the binding's constructor throws "FFI API is restricted", and the
// Null sealer is bound instead.
// (The file is absent until `composer install` has run; php-fpm must start regardless.)
$binding = __DIR__.'/../../vendor/venture/crypto-core/bindings/php/VentureCrypto.php';
if (is_file($binding)) {
    require_once $binding;
}
