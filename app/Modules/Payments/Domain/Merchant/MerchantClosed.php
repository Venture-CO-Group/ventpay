<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A rejected or disconnected merchant: its account is final, nothing more is
 * opened on it.
 */
final class MerchantClosed extends RuntimeException implements Conflict
{
    private function __construct(string $message, private readonly string $type)
    {
        parent::__construct($message);
    }

    public static function of(MerchantStatus $status): self
    {
        return $status === MerchantStatus::Disconnected
            ? new self('The merchant disconnected its account from the platform.', 'merchant-disconnected')
            : new self('The provider rejected this merchant account.', 'merchant-rejected');
    }

    public function problemType(): string
    {
        return $this->type;
    }
}
