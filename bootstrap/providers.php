<?php

declare(strict_types=1);

use App\Modules\Admin\Providers\AdminServiceProvider;
use App\Modules\Billing\Providers\BillingServiceProvider;
use App\Modules\Catalog\Providers\CatalogServiceProvider;
use App\Modules\Customers\Providers\CustomersServiceProvider;
use App\Modules\Dunning\Providers\DunningServiceProvider;
use App\Modules\Entitlements\Providers\EntitlementsServiceProvider;
use App\Modules\Fx\Providers\FxServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Invoicing\Providers\InvoicingServiceProvider;
use App\Modules\Ledger\Providers\LedgerServiceProvider;
use App\Modules\Metering\Providers\MeteringServiceProvider;
use App\Modules\Payments\Providers\PaymentsServiceProvider;
use App\Modules\Platform\Providers\PlatformServiceProvider;
use App\Modules\Reporting\Providers\ReportingServiceProvider;
use App\Modules\Subscriptions\Providers\SubscriptionsServiceProvider;
use App\Modules\Tax\Providers\TaxServiceProvider;
use App\Modules\Webhooks\Providers\WebhooksServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,

    // The seventeen ventPay modules — specifikáció 5. fejezet.
    PlatformServiceProvider::class,
    IdentityServiceProvider::class,
    CustomersServiceProvider::class,
    CatalogServiceProvider::class,
    SubscriptionsServiceProvider::class,
    MeteringServiceProvider::class,
    BillingServiceProvider::class,
    TaxServiceProvider::class,
    PaymentsServiceProvider::class,
    InvoicingServiceProvider::class,
    LedgerServiceProvider::class,
    DunningServiceProvider::class,
    FxServiceProvider::class,
    EntitlementsServiceProvider::class,
    WebhooksServiceProvider::class,
    ReportingServiceProvider::class,
    AdminServiceProvider::class,
];
