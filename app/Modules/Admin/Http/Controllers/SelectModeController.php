<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Which world the admin screens show, for this session (ADR 0004 §7, U2c).
 *
 * A POST, for the same reason the tenant selector is one. It writes the
 * session and nothing else — no domain row changes when somebody looks at the
 * other world. The live world may be LOOKED at before live payments are on
 * (it is empty); writing to it then is refused by `BindSessionTenant` (§10).
 */
final class SelectModeController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $mode = Mode::tryFrom((string) $request->input('mode'));

        if ($mode === null) {
            // Only the switch's two values ever arrive from the form.
            return back();
        }

        $request->session()->put(AdminScope::MODE_SESSION_KEY, $mode->value);

        return back();
    }
}
