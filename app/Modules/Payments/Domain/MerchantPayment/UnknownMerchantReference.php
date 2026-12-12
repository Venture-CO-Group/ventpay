<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * A reference the caller may not use: another guest's card, another
 * merchant's, a detached one, or none at all — one answer for all of them
 * (ADR 0012 14. (a)/(b)), so a caller cannot probe what exists.
 */
final class UnknownMerchantReference extends DomainException implements Unprocessable
{
    public static function of(string $field): self
    {
        $self = new self("The {$field} does not name anything this caller may use.");
        $self->field = $field;

        return $self;
    }

    private string $field = 'reference';

    public function problemType(): string
    {
        return 'unknown-reference';
    }

    public function problemParameters(): array
    {
        return ['field' => $this->field];
    }
}
