<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * Whether the bound tenant, in the bound world, wants a notification sent.
 *
 * No row means enabled: that is what ventPay did before the setting existed.
 */
interface NotificationSettings
{
    public function isEnabled(string $event): bool;

    /**
     * @return array<string, bool> event => enabled, only for events with a stored choice
     */
    public function stored(): array;

    /**
     * Owner only; audited only when the choice actually changes.
     *
     * @throws \InvalidArgumentException when the event is not in the catalogue
     */
    public function set(string $event, bool $enabled): void;
}
