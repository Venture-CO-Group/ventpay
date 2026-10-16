<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Requests\CustomerNotificationWriteRequest;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * The owner's switch for one customer notification. Owner only (the route
 * group and the contract), audited by the contract, Idempotency-Key by the route.
 */
final class CustomerNotificationWritesController
{
    public function __invoke(string $event, CustomerNotificationWriteRequest $request, NotificationSettings $settings): RedirectResponse
    {
        $back = redirect('/admin/customer-notifications');

        try {
            $settings->set($event, $request->enabled());
        } catch (InvalidArgumentException) {
            return $back->withErrors(['notification' => 'unknown'], 'notification-'.$event);
        }

        return $back->with('notificationWritten', $request->enabled() ? 'enabled' : 'disabled');
    }
}
