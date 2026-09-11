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
     * Parameters the caller already sent, echoed back so the message can be
     * built from a fixed sentence rather than from an exception message.
     *
     * An interface that accepted free text would sooner or later carry a
     * database error into an API response — the renderer's whole premise is
     * that nothing from a message reaches the body.
     *
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array;
}
