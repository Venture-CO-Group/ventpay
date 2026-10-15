<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Controllers\Concerns\AnswersMoneyActions;
use App\Modules\Admin\Http\Requests\RestoreAfterDisputeRequest;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Platform\Domain\Contracts\Authorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;
use RuntimeException;

/**
 * The restore button after a lost dispute (HUMAN-QUEUE #105 b): the same
 * Domain act as `ventpay:restore-after-lost-dispute` — `DisputeHolds::restore`
 * — for the OWNER, with a reason, an audit line (written by the Domain, with
 * the reason by reference) and an Idempotency-Key.
 *
 * The Domain asks `finance`; the route and this controller ask `owner`, the
 * stricter of the two, as the owner decided: a lost dispute put the
 * subscription out of service, and putting it back is not a finance chore.
 */
final class RestoreAfterLostDisputeController
{
    use AnswersMoneyActions;

    public function __invoke(string $subscription, RestoreAfterDisputeRequest $request, DisputeHolds $holds, Authorization $authorization): JsonResponse|RedirectResponse
    {
        $authorization->require('owner', 'subscription.restore_after_lost_dispute');

        // RLS makes another tenant's subscription simply not held: 404, the same
        // as one that was never held, or was restored a moment ago.
        abort_unless($holds->isHeld($subscription), 404);

        $back = url()->previous('/admin/subscriptions');

        try {
            $holds->restore($subscription, $request->reason());
        } catch (InvalidArgumentException|RuntimeException) {
            // Cancelled meanwhile, or the hold ended under us: nothing was written.
            return $this->refusal($request, 'restore_refused', 'The subscription cannot be restored.', 409, 'restore', $back);
        }

        return $this->done($request, $back, 'restored', ['restored' => true]);
    }
}
