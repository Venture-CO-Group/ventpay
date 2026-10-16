<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * Put a dead-lettered outbound delivery back in the queue (UI v2, U12).
 *
 * Owner only (the route group), with an `Idempotency-Key`. The write, its
 * checks and its audit line are `WebhookDeadLetter::resend()` — the same path
 * the `ventpay:resend-webhook` command takes; the minute sweep then sends it.
 * Nothing is typed in, so nothing free-text reaches the audit.
 *
 * A refusal (not dead-lettered any more, endpoint switched off, stopped by
 * the customer filter) comes back as a code the screen translates.
 */
final class WebhookReplayController
{
    public function __invoke(string $delivery, WebhookDeadLetter $deadLetter): RedirectResponse
    {
        $back = redirect('/admin/developer?tab=deliveries');

        try {
            $deadLetter->resend($delivery);
        } catch (InvalidArgumentException) {
            return $back->withErrors(['replay' => 'refused'], 'replay');
        }

        return $back->with('replayed', true);
    }
}
