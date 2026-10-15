<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Admin\Domain\Contracts\AdminSavedViews;
use App\Modules\Admin\Domain\ListCriteria;
use App\Modules\Admin\Domain\ListKind;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saved views of the lists (UI v2 U5): create, rename, delete — each a write,
 * so each carries an Idempotency-Key (the route), is bound to the session's
 * tenant and world (`admin.tenant`), and is audited.
 *
 * ONLY EVER YOUR OWN. Every statement behind the contract names the
 * signed-in administrator's ventSSO subject, so another administrator's view
 * id — in this tenant or another — is a 404, exactly like an id that was
 * never there. There is no role that reaches past that: an `owner` has views
 * of their own, like everybody.
 *
 * THE AUDIT NAMES THE VIEW BY ID AND THE LIST BY KIND, never the view's
 * name: the name is free text its owner typed, and free text does not go in
 * the trail (free text by reference).
 *
 * A VIEW IS A VALIDATED FILTER MAP, never a stored URL: it is checked
 * against the very rules the list's own query is checked against, and
 * normalised, so what comes back out is something the list accepts.
 */
final class SavedViewsController
{
    private const NAME = ['required', 'string', 'min:1', 'max:80', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    public function __construct(
        private readonly AdminSavedViews $views,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $identity = $this->identity($request);

        $data = $request->validate([
            'list' => ['required', 'string', Rule::enum(ListKind::class)],
            'name' => self::NAME,
            'params' => ['nullable', 'array'],
        ]);

        $kind = ListKind::from($data['list']);

        // The view of a list you may not open is not yours to keep.
        abort_unless(AdminRole::named($kind->minRole())->satisfiedBy($identity), 403);

        $params = $this->validParams($kind, is_array($data['params'] ?? null) ? $data['params'] : []);

        if ($this->views->count($identity->subject, $kind) >= (int) Config::get('ventpay.lists.saved_views_max', 20)) {
            throw ValidationException::withMessages(['name' => 'limit']);
        }

        $view = $this->views->create($identity->subject, $kind, trim($data['name']), $params);

        if ($view === null) {
            throw ValidationException::withMessages(['name' => 'taken']);
        }

        $this->audit->record('admin_saved_view.created', 'admin_saved_view', $view->id, $this->actors->actor(), ['list' => $kind->value]);

        return $request->wantsJson()
            ? response()->json(['id' => $view->id, 'name' => $view->name, 'params' => $params === [] ? (object) [] : $params], 201)
            : back(303);
    }

    public function rename(Request $request, string $view): JsonResponse|RedirectResponse
    {
        $identity = $this->identity($request);
        $data = $request->validate(['name' => self::NAME]);

        if (! $this->views->rename($identity->subject, $view, trim($data['name']))) {
            // Not yours and not there look the same — and so does a name you already use.
            abort_if(! $this->owns($identity->subject, $view), 404);

            throw ValidationException::withMessages(['name' => 'taken']);
        }

        $this->audit->record('admin_saved_view.renamed', 'admin_saved_view', $view, $this->actors->actor());

        return $request->wantsJson() ? response()->json(['id' => $view]) : back(303);
    }

    public function destroy(Request $request, string $view): JsonResponse|RedirectResponse
    {
        $identity = $this->identity($request);

        abort_unless($this->views->delete($identity->subject, $view), 404);

        $this->audit->record('admin_saved_view.deleted', 'admin_saved_view', $view, $this->actors->actor());

        return $request->wantsJson() ? response()->json(['id' => $view]) : back(303);
    }

    private function owns(string $subject, string $id): bool
    {
        foreach (ListKind::cases() as $kind) {
            foreach ($this->views->forAdmin($subject, $kind) as $mine) {
                if ($mine->id === $id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, string>
     */
    private function validParams(ListKind $kind, array $given): array
    {
        $rules = ListQueryRequest::rulesFor($kind);
        $allowed = $kind->paramKeys();
        $unknown = array_diff(array_keys($given), $allowed);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['params' => 'unknown']);
        }

        $validator = Validator::make($given, array_intersect_key($rules, array_flip($allowed)));

        return ListCriteria::from($kind, $validator->validate())->params();
    }

    private function identity(Request $request): SsoIdentity
    {
        $identity = $request->attributes->get('admin_identity');

        return $identity instanceof SsoIdentity ? $identity : abort(401);
    }
}
