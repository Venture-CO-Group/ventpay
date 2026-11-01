<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * Which gateway answers — the one question every caller used to settle by
 * reading `PAYMENTS_DRIVER` for itself (owner decision, 2026-11-01:
 * specifikáció 2.4, several gateways active at once).
 *
 * Three answers, because there are three different questions:
 *
 * - `active()`: where NEW money and NEW cards go for the bound tenant and
 *   world — its activated gateway account, or the configured driver when it
 *   activated none (which is exactly what happened before this existed).
 * - `ofReference()`: who owns an object that already exists. A payment made
 *   through Stripe is refunded through Stripe after the tenant moved to
 *   another gateway; asking the active one about it is asking a stranger.
 * - `configured()`: the deployment's default, for the few places that are
 *   about the deployment rather than a tenant (the reconciliation of the
 *   provider ledger, the deployment checks).
 *
 * The implementation is the ONLY reader of the driver setting
 * (`tests/Contract/GatewayDriverIsReadInOnePlaceTest`).
 */
interface GatewayProviders
{
    /** The deployment's configured driver (`PAYMENTS_DRIVER`), 'null' when unset. */
    public function configured(): string;

    /**
     * The bound tenant's gateway for the bound world: its active account's
     * provider, or the configured driver. Without a bound tenant, the
     * configured driver.
     */
    public function active(): string;

    /**
     * The provider that owns this reference for the bound tenant (the object
     * owner register), or the active one when nobody claimed it yet.
     */
    public function ofReference(string $reference): string;

    /**
     * Whether an inbound event from this provider is one we are prepared to
     * read: a known adapter that is the configured driver, or one some tenant
     * already has objects with (the owner register) AND the deployment can
     * build (its credential configured, behind the live switch or a test-mode
     * credential). A path segment is what a caller claims; this is what we
     * believe.
     */
    public function acceptsEventsFrom(string $provider): bool;
}
