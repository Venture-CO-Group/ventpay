<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Platform\Domain\Secrets\Secret;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * An owner's entry of a connector secret (ADR 0014): the value, and a reason.
 * Which account and what it is are in the route; the field is `api_key` for a
 * gateway and `agent_key` for an invoicer — both on the do-not-flash list.
 *
 * The value is read here once, into a {@see Secret}, and never validated into a
 * message: a failed rule's text names the field, not what was typed. A failure
 * flashes everything BUT the secret fields back.
 */
final class ConnectorSecretRequest extends FormRequest
{
    public const MAX_LENGTH = 512;

    public const FIELDS = ['api_key', 'agent_key'];

    /** One error bag per account, as the other connector forms have. */
    protected function prepareForValidation(): void
    {
        $this->errorBag = self::bagFor($this);
    }

    public static function bagFor(self $request): string
    {
        return $request->kind().'-'.(string) $request->route('account');
    }

    public function kind(): string
    {
        return str_contains((string) $this->route()?->getName(), 'invoicer') ? 'invoicer' : 'gateway';
    }

    public function field(): string
    {
        return $this->kind() === 'invoicer' ? 'agent_key' : 'api_key';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $rules = ['reason' => ['required', 'string', 'max:500']];

        // Removing needs no value; replacing needs one.
        if (str_ends_with((string) $this->route()?->getName(), '.remove')) {
            return $rules;
        }

        return $rules + [$this->field() => ['required', 'string', 'max:'.self::MAX_LENGTH]];
    }

    public function secret(): Secret
    {
        return new Secret((string) $this->validated($this->field()));
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException(
            $validator,
            redirect($this->getRedirectUrl())->withInput($this->except(self::FIELDS))->withErrors($validator->errors(), $this->errorBag),
        );
    }
}
