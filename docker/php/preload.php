<?php

declare(strict_types=1);

// ADR 0014: with ffi.enable=preload, PHP-FPM allows the FFI API only in preloaded code, so crypto-core's binding is
// preloaded here, and nothing else. (Absent until `composer install` has run on a fresh checkout; php-fpm must
// start regardless.)
$binding = __DIR__.'/../../vendor/venture/crypto-core/bindings/php/VentureCrypto.php';
if (is_file($binding)) {
    require_once $binding;
}
