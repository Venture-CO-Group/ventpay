<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Which document archive the fiscal PDF goes to.
 *
 * Mirrors InvoicerFactory and MailerFactory: the driver is configuration, and
 * a live one existing is a human decision (VENTVAULT_ENABLED). It differs from
 * both in one way, on purpose — there is no live adapter to name here yet.
 *
 * ventVault's `/v1` API is zero routes today (`docs/roadmap.md` F4b, blocked on
 * the ventSSO `client_credentials` grant it needs — see ventvault's own
 * `docs/api/openapi.yaml`, `paths: {}` by design). So `'ventvault'` exists in
 * this factory only as a NAME the switch can guard; asking for it fails with an
 * explanation instead of a class that pretends there is something to call.
 * Building one now would be exactly the "quick local version of ventVault"
 * the fourteen prohibitions rule out (#8) — a client for an API that is not
 * there is not a client, it is a guess.
 *
 * The default driver is `'pending'`, not `'null'` like the other factories'.
 * `PendingVaultArchive` is not a null object: it writes real, unencrypted
 * bytes to a local disk while ventVault does not exist, and naming it what
 * the do-nothing drivers are called would say it does less than it does.
 */
final class DocumentArchiveFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): DocumentArchive
    {
        $driver ??= (string) Config::get('ventpay.invoicing.archive.driver', 'pending');

        if ($driver === 'ventvault') {
            // The switch first: asking for the live driver without
            // VENTVAULT_ENABLED is the ordinary "flip a human decision"
            // refusal every other factory gives, and it should read the
            // same way here.
            LiveSwitch::guard($driver, 'ventpay.family.ventvault_enabled', 'VENTVAULT_ENABLED');

            // And even with the switch on, there is nothing this factory can
            // build: no route exists yet to build a client against.
            throw new RuntimeException(
                "The 'ventvault' archive driver is configured and VENTVAULT_ENABLED is on, but ventVault's "
                .'/v1 API has zero routes today (see HUMAN-QUEUE and docs/roadmap.md F4b) — there is nothing '
                .'to call yet.'
            );
        }

        return match ($driver) {
            'pending' => $this->container->make(PendingVaultArchive::class),
            default => throw new RuntimeException("No document archive named '{$driver}' exists yet."),
        };
    }
}
