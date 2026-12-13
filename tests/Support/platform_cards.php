<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Shared by the Connect V6b tests: a guest's card saved with the PLATFORM
 * (the tenant's own provider account), the thing a merchant clone starts from.
 */

function pc_as_tenant(callable $run, Mode $mode = Mode::Test): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, $mode);

    try {
        return $run();
    } finally {
        $context->forget();
    }
}

/**
 * A card the guest saved with the PLATFORM (the tenant's own provider
 * account), with the platform mandate that made it a saved card.
 *
 * @param  array<string, mixed>  $card
 */
function pc_platform_card(string $customerRef, array $card = [], bool $mandate = true): string
{
    return pc_as_tenant(function () use ($customerRef, $card, $mandate) {
        $customers = app(Customers::class);
        $customer = $customers->findByExternalRef($customerRef) ?? $customers->create($customerRef, null, $customerRef);
        $now = Carbon::now();
        $tenant = test()->tenant->id;

        DB::table('gateway_customers')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'customer_id' => $customer->id, 'provider' => 'null',
            'livemode' => false, 'gateway_reference' => 'null_pcus_'.Str::random(10), 'created_at' => $now,
        ]);

        $id = (string) Str::uuid();
        DB::table('payment_methods')->insert($card + [
            'id' => $id, 'tenant_id' => $tenant, 'customer_id' => $customer->id, 'gateway_token' => 'null_ppm_'.Str::random(10),
            'provider' => 'null', 'brand' => 'visa', 'last_four' => '4242', 'exp_month' => 12, 'exp_year' => 2030,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($mandate) {
            DB::table('mandates')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'payment_method_id' => $id, 'accepted_at' => $now,
                'text_version' => 'platform-1', 'text' => 'A platform terhelheti.', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $id;
    });
}
