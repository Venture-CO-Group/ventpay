<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;

/*
 * HUMAN-QUEUE #127: a ventPay template key is the name of a ventMail stored
 * template. ventMail accepts /^[a-z0-9][a-z0-9._-]*$/i up to 128 characters;
 * ventPay keeps to the lower-case subset, so a key never depends on
 * ventMail's case-insensitivity.
 */
it('minden sablonkulcs a ventMail névszabályán belül, a kisbetűs részhalmazban van', function () {
    $all = app(NotificationCatalogue::class)->all();

    expect($all)->not->toBeEmpty();

    foreach ($all as $notification) {
        expect($notification->template)->toMatch('/^[a-z0-9][a-z0-9._-]*$/')
            ->and(strlen($notification->template))->toBeLessThanOrEqual(128);
    }
});
