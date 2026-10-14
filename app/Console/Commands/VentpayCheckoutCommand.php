<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Billing\Application\SubscriptionCheckouts;
use App\Modules\Billing\Domain\Checkout\SubscriptionCheckout;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The checkout from the operator's side (HUMAN-QUEUE #119): the same path
 * `POST /v1/checkout-sessions` takes, for a support case or an end-to-end
 * check in test mode, where no consumer app is wired up yet.
 *
 * Prints the hosted page's address once — it is not stored anywhere.
 */
final class VentpayCheckoutCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:checkout
        {tenant : The tenant slug}
        {customer_ref : The consumer app\'s own reference, e.g. ventmail:ws_123}
        {plan_version : The plan version id}
        {--currency=HUF : The price\'s currency}
        {--interval=month : The price\'s interval}
        {--name= : The customer\'s name, when the reference is new}
        {--email= : The customer\'s invoice email, when the reference is new}
        {--country= : The billing country (ISO 3166-1 alpha-2), when none is recorded}
        {--success-url= : Where the page sends the customer after saving the card}
        {--cancel-url= : Where the page sends the customer on cancel}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Start a subscription on the gateway\'s hosted card page and print the page\'s address';

    public function handle(TenantDirectory $directory, TenantContext $tenants, Customers $customers, SubscriptionCheckouts $checkouts): int
    {
        $mode = $this->chosenMode();

        $slug = (string) $this->argument('tenant');
        $tenant = null;

        foreach ($directory->all() as $candidate) {
            if ($candidate->slug === $slug) {
                $tenant = $candidate;
            }
        }

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $home = rtrim((string) Config::get('app.url'), '/');

        try {
            /** @var SubscriptionCheckout $started */
            $started = $tenants->runFor($tenant->id, function () use ($customers, $checkouts, $home): SubscriptionCheckout {
                $reference = (string) $this->argument('customer_ref');
                $email = $this->stringOption('email');
                $customer = $customers->findByExternalRef($reference)
                    ?? $customers->create($this->stringOption('name') ?? $reference, $email, $reference);
                $country = $this->stringOption('country');

                return $checkouts->start(
                    customerId: $customer->id,
                    planVersionId: (string) $this->argument('plan_version'),
                    currency: strtoupper((string) $this->option('currency')),
                    interval: (string) $this->option('interval'),
                    intervalCount: 1,
                    successUrl: $this->stringOption('success-url') ?? $home.'/health',
                    cancelUrl: $this->stringOption('cancel-url') ?? $home.'/health',
                    idempotencyKey: 'console:'.Str::uuid(),
                    billing: new BillingProfile(address: $country === null ? null : ['country' => $country]),
                    invoiceEmail: $email,
                );
            }, $mode);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('checkout', $started->checkout->id);
        $this->components->twoColumnDetail('subscription', $started->subscription->id.' ('.$started->subscription->state->value.')');
        $this->components->twoColumnDetail('expires', (string) $started->checkout->expiresAt?->toIso8601String());
        $this->line((string) $started->checkout->url);

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
