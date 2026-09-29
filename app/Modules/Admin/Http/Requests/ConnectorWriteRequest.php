<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An owner's write on the connectors screen (HUMAN-QUEUE #71): a reason, and
 * nothing else — which account and what happens are in the route.
 */
final class ConnectorWriteRequest extends FormRequest
{
    /**
     * Its own error bag per account: an error on one form must not light up
     * every other account's.
     */
    protected function prepareForValidation(): void
    {
        $this->errorBag = self::bagFor($this);
    }

    public static function bagFor(self $request): string
    {
        $kind = str_contains((string) $request->route()?->getName(), 'invoicer') ? 'invoicer' : 'gateway';

        return $kind.'-'.(string) $request->route('account');
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
