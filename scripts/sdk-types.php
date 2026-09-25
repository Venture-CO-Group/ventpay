<?php

declare(strict_types=1);
use Tests\Support\Sdk\OpenApiTypeScript;

// Writes sdk/ventpay-v1.ts from docs/openapi/ventpay-v1.yaml (M5.2b).
// A development tool: `make sdk-types`. The contract test fails when the
// committed file and the specification drift apart.

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
file_put_contents(
    $root.'/sdk/ventpay-v1.ts',
    OpenApiTypeScript::fromFile($root.'/docs/openapi/ventpay-v1.yaml'),
);

echo "sdk/ventpay-v1.ts written.\n";
