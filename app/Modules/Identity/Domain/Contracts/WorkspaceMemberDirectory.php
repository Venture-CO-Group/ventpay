<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\MemberView;

/**
 * The members of the BOUND tenant, as the mirror last saw them (ADR 0006, 3).
 */
interface WorkspaceMemberDirectory
{
    /**
     * @return list<MemberView> most recently seen first
     */
    public function members(): array;
}
