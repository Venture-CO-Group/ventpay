<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Customers\Domain\CustomerPage;
use App\Modules\Customers\Domain\CustomerProfile;
use App\Modules\Platform\Domain\Listing\ListFilter;

/**
 * The customer base for people who look at it — the admin list and profile.
 *
 * SEPARATE FROM `Customers`, which the billing path calls to create and
 * resolve customers. That contract is deliberately thin ("nothing else about
 * a person should travel further than it has to"); this one carries the
 * address, the tax identity and the e-mail, and it exists for a screen that
 * a `support` role opens. Widening `Customers` would have put all of that
 * within reach of every module that only needed an id.
 */
interface CustomerBrowse
{
    /**
     * A page of customers, oldest first, keyset-paged.
     *
     * @param  string|null  $cursor  a `KeysetCursor` token; anything malformed
     *                               starts from the beginning
     */
    public function page(?string $cursor = null, int $limit = 25, ListFilter $filter = new ListFilter): CustomerPage;

    /**
     * One customer, whole — or null when there is none by that id in the
     * bound tenant, which the caller answers with a 404. Another tenant's
     * customer and a customer that never existed must be indistinguishable.
     */
    public function profile(string $customerId): ?CustomerProfile;

    /**
     * Customer names by id, for lists that show whose document or payment a
     * row is. Ids that are not this tenant's customers are simply absent —
     * never an error, never another tenant's name.
     *
     * @param  list<string>  $customerIds
     * @return array<string, string> id => name
     */
    public function namesOf(array $customerIds): array;
}
