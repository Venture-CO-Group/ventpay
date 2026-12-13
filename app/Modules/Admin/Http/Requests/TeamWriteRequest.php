<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberReason;
use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What every write on the operator team page carries: WHY, from a closed list
 * (never free text — ventPay's audit keeps it for years, ventSSO gets a
 * sentence built from the code), plus who is asking and the retry key.
 *
 * Errors go to the `team` bag, one for the whole page.
 */
abstract class TeamWriteRequest extends FormRequest
{
    protected $errorBag = 'team';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', Rule::enum(MemberReason::class)]];
    }

    /** The reason, the signed-in administrator's ventSSO subject and the Idempotency-Key. */
    public function change(): MemberChange
    {
        $identity = $this->attributes->get('admin_identity');
        $key = $this->header('Idempotency-Key');

        return new MemberChange(
            actorSubject: $identity instanceof SsoIdentity ? $identity->subject : '',
            reason: MemberReason::from((string) $this->validated('reason')),
            idempotencyKey: is_string($key) && $key !== '' ? $key : null,
        );
    }
}
