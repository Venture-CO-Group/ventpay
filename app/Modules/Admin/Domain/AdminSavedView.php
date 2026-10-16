<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

/** One administrator's saved filter set for one list. */
final readonly class AdminSavedView
{
    /** @param array<string, string> $params */
    public function __construct(
        public string $id,
        public ListKind $kind,
        public string $name,
        public array $params,
    ) {}
}
