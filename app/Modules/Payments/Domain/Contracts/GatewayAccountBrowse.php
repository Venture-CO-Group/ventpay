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
}
