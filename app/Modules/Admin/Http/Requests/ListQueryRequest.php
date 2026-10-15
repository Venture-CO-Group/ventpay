<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Domain\ListCriteria;
use App\Modules\Admin\Domain\ListKind;
use App\Modules\Admin\Http\Controllers\PageSize;
use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The question an admin list is asked, from the query string (UI v2 U5).
 *
 * THE URL IS THE STATE — filters, the open drawer, the cursor — so a link is
 * shareable and Back works, and so the URL is INPUT: validated here, for the
 * list the route names (`->defaults('list', …)`), and nowhere downstream
 * takes a raw query value.
 *
 * AN INVALID QUERY IS REFUSED, NOT GUESSED AT. The old behaviour fell back
 * to "all rows" for an unknown state, which showed more than was asked for
 * and hid that the link was wrong. Now the admin lands on the plain list
 * with the reason in the shared `errors` prop (a 302 — an Inertia visit
 * follows it), and JSON callers get the ordinary 422.
 *
 * `limit` and `cursor` stay lenient on purpose: `PageSize` clamps a limit
 * and `KeysetCursor::decode` turns a malformed token into "from the
 * beginning" — both already pinned by tests, and neither can name anything
 * but a position.
 */
final class ListQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The role is the route's (`admin.session:<role>`), per list.
        return true;
    }

    public function kind(): ListKind
    {
        $list = $this->route('list');

        return is_string($list) && ListKind::tryFrom($list) !== null
            ? ListKind::from($list)
            : throw new \LogicException('A list route without a known `list` default.');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor($this->kind());
    }

    /**
     * The rules for one list — also what a saved view and an export are
     * re-validated against, so the three can never disagree about what a
     * filter is.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(ListKind $kind): array
    {
        $keys = $kind->filterKeys();
        $rules = [
            'open' => ['nullable', 'uuid'],
            'cursor' => ['nullable', 'string', 'max:256'],
        ];

        if (($stateKey = $kind->stateKey()) !== null) {
            $rules[$stateKey] = ['nullable', 'string', Rule::in($kind->stateValues())];
        }

        if (in_array('q', $keys, true)) {
            $rules['q'] = ['nullable', 'string', 'max:100'];
        }

        if (in_array('currency', $keys, true)) {
            $rules['currency'] = ['nullable', 'string', 'regex:/^[A-Z]{3}$/'];
        }

        if (in_array('low', $keys, true)) {
            $rules['low'] = ['nullable', 'in:0,1,true,false'];
        }

        if (in_array('from', $keys, true)) {
            $rules['from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'];
        }

        return $rules;
    }

    /** The signed-in administrator's ventSSO subject — set by `admin.session`. */
    public function subject(): string
    {
        $identity = $this->attributes->get('admin_identity');

        return $identity instanceof SsoIdentity ? $identity->subject : abort(401);
    }

    public function criteria(): ListCriteria
    {
        $validated = $this->validated();
        $cursor = $validated['cursor'] ?? null;
        $open = $validated['open'] ?? null;

        return ListCriteria::from(
            $this->kind(),
            $validated,
            cursor: is_string($cursor) ? $cursor : null,
            limit: PageSize::from($this->query('limit')),
            open: is_string($open) ? $open : null,
        );
    }

    /** The plain list: what an unusable link falls back to. */
    protected function getRedirectUrl(): string
    {
        return route($this->kind()->routeName());
    }
}
