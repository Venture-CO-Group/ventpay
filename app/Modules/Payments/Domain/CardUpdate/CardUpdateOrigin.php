<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

/** Who asked for a card update link (M7.6): a consumer app through /v1, or the dunning notice. */
enum CardUpdateOrigin: string
{
    case Api = 'api';
    case Dunning = 'dunning';
}
