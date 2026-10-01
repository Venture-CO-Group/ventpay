<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use InvalidArgumentException;

/**
 * The shape a consuming app's own reference for a customer must have
 * (`customers.external_ref`) — an opaque id, never free text.
 *
 * `<app-prefix>:<opaque-id>`, e.g. `ventcookie:tenant_42`. The prefix names
 * which family app the reference belongs to: it is what a consumer reads out
 * of `entitlement.changed` / `subscription.*` (`customer_ref`, M6
 * family-integration) to decide whether an event is its own, and a value with
 * no prefix cannot be told apart from another app's the day a tenant runs two
 * of them.
 *
 * `@` is refused by the character classes alone — neither the prefix nor the
 * id allows it — but a caller HAS sent an e-mail address here (PR #95
 * review): a person's PII in a column with no retention rule of its own
 * outside `forget()`. Free text — a name, a note — fails the same way, for
 * the same reason: this column is a lookup key, not a description.
 */
final class ExternalRef
{
    // `\z`, not `$` (SHOULD #5 review, the same reasoning
    // `DatabaseWebhookEndpoints::CUSTOMER_REF_PREFIX_FORMAT` already carries
    // for the identical prefix half): PCRE's `$` matches at the end of the
    // subject OR right before a trailing newline, so `$` alone lets
    // `"ventcookie:tenant_1\n"` through this check. `\z` matches only the
    // true end, with no exception.
    private const FORMAT = '/^[a-z][a-z0-9-]*:[A-Za-z0-9._-]{1,128}\z/';

    /**
     * Null is a valid answer — the reference is optional — and is left alone.
     */
    public static function assertValid(?string $value): void
    {
        if ($value === null) {
            return;
        }

        if (preg_match(self::FORMAT, $value) !== 1) {
            throw new InvalidArgumentException(
                // The value itself is NOT quoted back: what this refuses is
                // precisely an e-mail address or a name, and an exception
                // message travels to the log, failed_jobs and error reports.
                'The external_ref is not valid: expected \'<app-prefix>:<opaque-id>\' '.
                "(e.g. 'ventcookie:tenant_42') — an opaque id, not free text or an e-mail address."
            );
        }
    }
}
