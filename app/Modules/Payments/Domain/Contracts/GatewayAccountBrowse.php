<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\GatewayAccountView;

/**
 * The bound tenant's provider accounts, for the connectors screen. Read only.
 */
interface GatewayAccountBrowse
{
    /**
     * @return list<GatewayAccountView>
     */
    public function all(): array;

    /**
     * The configured payments driver, if it names an adapter that exists —
     * otherwise 'unknown'. Never the raw environment value: a key pasted into
     * the wrong line would otherwise reach a page.
     */
    public function configuredDriver(): string;
}
