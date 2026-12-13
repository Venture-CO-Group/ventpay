<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Identity\Domain\MemberRole;
use Illuminate\Validation\Rule;

/** Giving a member of the operator team another role: `admin` or `member`. */
final class ChangeTeamMemberRoleRequest extends TeamWriteRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::enum(MemberRole::class)],
            ...parent::rules(),
        ];
    }

    public function role(): MemberRole
    {
        return MemberRole::from((string) $this->validated('role'));
    }
}
