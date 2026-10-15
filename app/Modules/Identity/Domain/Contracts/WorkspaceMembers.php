<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\SsoIdentity;

/**
 * The membership mirror's writer (ADR 0006, 2): an idempotent upsert of a
 * verified identity into the BOUND tenant. The mirror is for display and audit
 * context — authorization never reads it.
 */
interface WorkspaceMembers
{
    public function record(SsoIdentity $identity): void;
}
