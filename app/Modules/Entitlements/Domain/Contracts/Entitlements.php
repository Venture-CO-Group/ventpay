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

    /**
     * The same question about ONE product (`ventwatch`): only its
     * subscriptions count, so one app's plan never answers for another's.
     * A suite that contains the product (`ventpay.entitlements.suites`) counts
     * as the app plan it contains; next to the app's own paid plan, the larger.
     * A customer with neither is `revoked`; an unknown reference is null.
     *
     * A read only: no snapshot and no `entitlement.changed` come from it —
     * the history is of the customer's one unscoped entitlement.
     */
    public function forProduct(string $externalRef, string $productKey): ?EntitlementSnapshot;

    /** Forget the cached answer, because something that feeds it moved. */
    public function forget(string $customerId): void;

    /**
     * Works the entitlement out now and records it — with
     * `entitlement.changed` — if it differs from the last one, WITHOUT
     * caching it (v1.2.1). For the change listener: an app that only listens
     * must hear about a change nobody read, and a cached answer written from
     * inside the relay could outlive a later change of the same pass until
     * that change is relayed.
     */
    public function record(string $customerId): void;
}
