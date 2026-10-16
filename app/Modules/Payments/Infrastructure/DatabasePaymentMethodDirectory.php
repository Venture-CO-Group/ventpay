<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Payments\Domain\Payment\PaymentMethodSummary;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class DatabasePaymentMethodDirectory implements PaymentMethodDirectory
{
    public function __construct(private DatabaseManager $database) {}

    public function of(string $customerId): array
    {
        if (! Str::isUuid($customerId)) {
            return [];
        }

        // FIVE COLUMNS, NAMED. Not `select *` trimmed afterwards: the token
        // and the provider never leave the database for this read, so there
        // is no object in memory that a later change could accidentally
        // serialise.
        $rows = $this->database->connection()->table('payment_methods')
            ->select(['brand', 'last_four', 'exp_month', 'exp_year', 'detached_at'])
            ->where('customer_id', $customerId)
            ->orderByRaw('detached_at is not null')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $rows->map(fn (object $row): PaymentMethodSummary => new PaymentMethodSummary(
            brand: $row->brand === null ? null : (string) $row->brand,
            lastFour: $row->last_four === null ? null : (string) $row->last_four,
            detachedAt: $row->detached_at === null ? null : Carbon::parse((string) $row->detached_at),
            expMonth: $row->exp_month === null ? null : (int) $row->exp_month,
            expYear: $row->exp_year === null ? null : (int) $row->exp_year,
        ))->values()->all();
    }
}
