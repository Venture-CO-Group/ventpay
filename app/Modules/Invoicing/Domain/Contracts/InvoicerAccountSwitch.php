<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

/**
 * Which invoicer account new fiscal documents are issued on (HUMAN-QUEUE #71
 * c, owner decision of 2026-09-28): switchable at any time; a document already
 * created — issued or still pending — keeps the account it was created on and
 * finishes there; the next one starts on the new account. An owner write,
 * audited, with the reason stated.
 */
interface InvoicerAccountSwitch
{
    public function activate(string $accountId, string $reason): void;
}
