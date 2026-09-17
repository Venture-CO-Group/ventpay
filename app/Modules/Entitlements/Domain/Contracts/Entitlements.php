<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Domain\Contracts;

use App\Modules\Entitlements\Domain\EntitlementSnapshot;

/**
 * What a customer may use (specifikáció 15.3).
 *
 * The answer is a snapshot rather than a set of permissions to evaluate: the
 * consuming app caches it and acts on it while ventPay is unreachable, which
 * it cannot do with a question it has to ask again.
 */
interface Entitlements
{
    public function forCustomer(string $customerId): EntitlementSnapshot;

    /**
     * By the reference the consuming app knows — `ventstudio:tenant_42`.
     *
     * @return EntitlementSnapshot|null null when no customer carries that
     *                                  reference, which is not the same as a
     *                                  customer with nothing
     */
    public function forExternalRef(string $externalRef): ?EntitlementSnapshot;

    /** Forget the cached answer, because something that feeds it moved. */
    public function forget(string $customerId): void;
}
