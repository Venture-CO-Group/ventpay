<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Identity\Domain\MemberRole;
use Illuminate\Validation\Rule;

/** Inviting a person to the operator team: an address and a role — `admin` or `member`, never `owner`. */
final class InviteTeamMemberRequest extends TeamWriteRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'role' => ['required', 'string', Rule::enum(MemberRole::class)],
            ...parent::rules(),
        ];
    }

    public function email(): string
    {
        return trim((string) $this->validated('email'));
    }

    public function role(): MemberRole
    {
        return MemberRole::from((string) $this->validated('role'));
    }
}
