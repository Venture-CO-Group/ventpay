<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    /**
     * ventPay seeds no identities — users live in ventSSO.
     * Reference data (chart of accounts, tax rates) arrives with M0.5 and M3.2.
     */
    public function run(): void
    {
        //
    }
}
