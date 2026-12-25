<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\CustomerAccount\CustomerLicence;
use App\Modules\Reporting\Domain\CustomerAccount\CustomerSpend;
use App\Modules\Reporting\Domain\CustomerAccount\SpendNotConvertible;
use Illuminate\Support\Carbon;

/**
 * One customer's account, for the customer's own hub (ventHub): what it
 * holds and what it was billed, in forint. ventPay is the only place money
 * and exchange rates are computed; the hub shows these figures as they are.
 */
interface CustomerAccountReport
{
    /**
     * The customer's subscriptions that grant access now
     * (`SubscriptionState::grantsEntitlement()`), one per subscription.
     *
     * @return list<CustomerLicence>
     */
    public function licences(string $customerId, Carbon $now): array;

    /**
     * The last `$months` calendar months, the current one included, in the
     * tenant's time zone: issued documents, net of what was credited on them,
     * each converted to forint once at the MNB rate of the day it was issued.
     *
     * @throws SpendNotConvertible
     */
    public function spend(string $customerId, Carbon $now, int $months): CustomerSpend;
}
