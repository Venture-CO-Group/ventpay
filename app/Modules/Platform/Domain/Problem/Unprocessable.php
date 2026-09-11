<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Problem;

/**
 * A domain exception that means "understood, and refused".
 *
 * The request was well formed and the rule said no — an expired coupon, a
 * discount that cannot be combined. 422, not 400: nothing about the syntax
 * would help the caller fix it.
 */
interface Unprocessable
{
    public function problemType(): string;

    /**
     * Safe to show the caller: it explains their own input back to them, and
     * says nothing about anyone else's data.
     */
    public function problemDetail(): string;
}
