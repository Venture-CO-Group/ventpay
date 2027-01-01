<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Token packages in euro as well as forint (M6.14).
 *
 * The forint-only check widens to the currencies `TokenPackages::CURRENCIES`
 * sells in. A package has ONE price: selling in a second currency is a second
 * package, so the currency of an order is the package's own and never a
 * choice made somewhere along the way. Every existing row is a forint price,
 * one per package (unique per currency, and only one currency existed), so
 * both constraints hold on the rows there are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table token_package_prices drop constraint token_package_prices_forint_only');
        DB::statement("alter table token_package_prices add constraint token_package_prices_currency_sold check (currency in ('HUF', 'EUR'))");
        DB::statement('alter table token_package_prices add constraint token_package_prices_one_price unique (token_package_id)');
    }

    /**
     * Refused by the check once a euro package exists, and that is the right
     * answer: the package may have been sold.
     */
    public function down(): void
    {
        DB::statement('alter table token_package_prices drop constraint token_package_prices_one_price');
        DB::statement('alter table token_package_prices drop constraint token_package_prices_currency_sold');
        DB::statement("alter table token_package_prices add constraint token_package_prices_forint_only check (currency = 'HUF')");
    }
};
