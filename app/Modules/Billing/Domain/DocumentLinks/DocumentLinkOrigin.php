<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

/** Who asked for a document link: a consumer app (`/v1`) or an admin. */
enum DocumentLinkOrigin: string
{
    case Api = 'api';
    case Admin = 'admin';
}
