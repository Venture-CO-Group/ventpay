<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure;

use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerPage;
use App\Modules\Customers\Domain\CustomerProfile;
use App\Modules\Customers\Domain\CustomerSummary;
use App\Modules\Customers\Domain\TaxIdentityRef;
use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The customer base, read for the admin screens.
 *
 * NO TENANT PREDICATE, as in `DatabaseSubscriptionBrowse`: the application
 * connection runs under row level security and `ventpay_app` is neither a
 * superuser nor `BYPASSRLS`, so another tenant's rows are not filtered out
 * here — they are never visible to begin with. A test asserts that an
 * unbound connection returns nothing at all.
 */
final readonly class DatabaseCustomerBrowse implements CustomerBrowse
{
    public function __construct(
        private DatabaseManager $database,
        private Customers $customers,
    ) {}

    public function page(?string $cursor = null, int $limit = 25, ListFilter $filter = new ListFilter): CustomerPage
    {
        // Bounded here and not only in the controller: this is a contract,
        // and the next caller will not have read the controller.
        $limit = max(1, min($limit, 100));

        $query = $this->table('customers')
            ->select(['id', 'name', 'email', 'created_at'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit + 1);

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        if (($like = $filter->likePattern()) !== null) {
            $query->where(fn ($q) => $q->whereRaw("name ilike ? escape '\\'", [$like])->orWhereRaw("email ilike ? escape '\\'", [$like]));
        }

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new CustomerPage(
            customers: array_map(fn (object $row): CustomerSummary => new CustomerSummary(
                id: (string) $row->id,
                name: (string) $row->name,
                email: $row->email === null ? null : (string) $row->email,
                createdAt: Carbon::parse((string) $row->created_at),
            ), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function profile(string $customerId): ?CustomerProfile
    {
        // A UUID BEFORE THE QUERY. The id arrives from a URL, and a
        // non-uuid would fail Postgres' cast — an unhandled 500, with the
        // value written into the exception message: the cursor's bug again,
        // one parameter over.
        if (! Str::isUuid($customerId)) {
            return null;
        }

        $customer = $this->table('customers')->where('id', $customerId)->first();

        if ($customer === null) {
            return null;
        }

        $billing = $this->table('customer_billing_profiles')->where('customer_id', $customerId)->first();

        $tax = $billing?->tax_identity_id === null
            ? null
            : $this->table('tax_identities')->where('id', $billing->tax_identity_id)->first();

        return new CustomerProfile(
            id: (string) $customer->id,
            name: (string) $customer->name,
            email: $customer->email === null ? null : (string) $customer->email,
            externalRef: $customer->external_ref === null ? null : (string) $customer->external_ref,
            createdAt: Carbon::parse((string) $customer->created_at),
            currency: $billing === null ? null : (string) $billing->currency,
            invoiceEmail: $billing?->invoice_email === null ? null : (string) $billing->invoice_email,
            // THE SAME READ THE INVOICE USES. A second query for "the
            // customer's address" would agree with it until the day the
            // choice of address changes, and then the screen would show
            // one address while the invoice carried another.
            address: $this->customers->billingAddress($customerId),
            taxIdentity: $tax === null ? null : new TaxIdentityRef(
                kind: (string) $tax->kind,
                value: (string) $tax->value,
                country: (string) $tax->country,
                validatedAt: $tax->validated_at === null ? null : Carbon::parse((string) $tax->validated_at),
            ),
        );
    }

    public function namesOf(array $customerIds): array
    {
        // Only well-formed ids reach the query, for the same reason as
        // `profile()`; and none at all means no query.
        $ids = array_values(array_unique(array_filter($customerIds, fn (string $id): bool => Str::isUuid($id))));

        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> $names */
        $names = $this->table('customers')->whereIn('id', $ids)->pluck('name', 'id')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();

        return $names;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
