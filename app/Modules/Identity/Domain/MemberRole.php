<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * The organization roles ventPay may GIVE in ventSSO. `owner` is deliberately
 * not a case: ventSSO never lets a service key make one (a 422), and the
 * people who are owners are changed by people, in ventSSO.
 */
enum MemberRole: string
{
    case Admin = 'admin';
    case Member = 'member';
}
