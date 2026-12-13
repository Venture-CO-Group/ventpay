<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * WHY an administrator changes the team — a CLOSED list, not free text.
 *
 * ventSSO requires a `reason` on every service write (3–500 characters) and
 * keeps it in its own hash-chained audit. ventPay's audit is append-only and
 * kept for years with no deletion path, so a sentence an administrator typed
 * (a name, a grievance) must not land there (HUMAN-QUEUE #72, #95 c). A code
 * does neither harm: ventPay records the code, ventSSO receives the sentence
 * built from it.
 */
enum MemberReason: string
{
    case NewColleague = 'new_colleague';
    case RoleReview = 'role_review';
    case LeftTheTeam = 'left_the_team';
    case Returned = 'returned';
    case AccessReview = 'access_review';

    /** The sentence ventSSO stores: who asked from where, what, and why — in English, 3–500 characters. */
    public function sentence(string $action): string
    {
        return "ventPay operator team: {$action} — {$this->label()}.";
    }

    private function label(): string
    {
        return match ($this) {
            self::NewColleague => 'a new colleague joins the team',
            self::RoleReview => 'periodic role review',
            self::LeftTheTeam => 'the person left the team',
            self::Returned => 'the person returned to the team',
            self::AccessReview => 'access review',
        };
    }
}
