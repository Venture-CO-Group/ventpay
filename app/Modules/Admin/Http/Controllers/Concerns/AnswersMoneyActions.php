<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers\Concerns;

use App\Modules\Admin\Application\SensitiveOperationRefused;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The two answers an admin money action gives, for its two callers.
 *
 * A fetch asking for JSON gets RFC 7807 with the code as the problem type
 * (`https://ventpay.app/problems/limit_exceeded`) and the right status — the
 * ADR's shape. An Inertia visit gets the shape every other refusal on these
 * screens has: a redirect back with the code in the form's own error bag, which
 * the screen translates. Either way a refusal is an error response, so the
 * idempotency middleware gives the key back.
 */
trait AnswersMoneyActions
{
    /**
     * @param  array<string, mixed>  $extensions
     */
    private function refusal(Request $request, string $code, string $detail, int $status, string $bag, string $back, array $extensions = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return Problem::response($status, $code, str_replace('_', ' ', ucfirst($code)), $detail, $extensions);
        }

        // A step-up names where the person proves the second factor; the
        // screen opens it, then sends the same request again (ADR 0005).
        $stepUp = $extensions['step_up_url'] ?? null;

        return redirect($back)->withErrors(['action' => $code] + (is_string($stepUp) ? ['step_up_url' => $stepUp] : []), $bag);
    }

    private function refused(Request $request, SensitiveOperationRefused $e, string $bag, string $back): JsonResponse|RedirectResponse
    {
        return $this->refusal($request, $e->problem, $e->getMessage(), $e->status, $bag, $back, $e->extensions);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function done(Request $request, string $back, string $flash, array $body): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return new JsonResponse($body);
        }

        return redirect($back)->with($flash, $body);
    }
}
