<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * Write down which provider account the configured credential reaches, for
 * the bound tenant. Charging refuses without that record (a test key aimed at
 * a live account must be detectable), and until now nothing in production
 * created it (HUMAN-QUEUE #109 b).
 *
 * Asks the provider, never takes the account id from a person. Idempotent; a
 * DIFFERENT account than the one on record is refused, never re-pointed.
 */
interface GatewayAccountRegistration
{
    /**
     * @param  bool  $replace  a human-approved re-point (e.g. test → live at go-live), audited
     * @return string the provider's account id
     *
     * @throws \RuntimeException
     */
    public function register(string $provider, bool $replace = false): string;
}
