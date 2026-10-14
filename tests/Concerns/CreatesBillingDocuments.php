<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A real billing document, built the short way.
 *
 * The Tax tests need one because a determination now carries a foreign key to
 * the document it decided — which it should, since the column and the
 * one-per-document index live in the Tax migration, and a determination citing
 * a document nobody can find is a tax decision with no subject.
 *
 * Raw inserts rather than the Billing module's own path: these tests are about
 * Tax, and driving a billing run here would make every Tax failure a suspect in
 * Billing too. What is needed is a row that exists and belongs to this tenant.
 */
trait CreatesBillingDocuments
{
    /**
     * The rate fixture below writes on the OWNER connection, which is outside
     * the transaction the suite rolls back — so the row survived into every
     * later test in the run. `LoadsTaxRates` had already solved exactly this,
     * including the part that is not obvious: clearing on the way IN, never on
     * the way out, because a DELETE from the owner session waits on the still
     * open test transaction that references these rates, and neither side
     * moves. Using that trait instead of a second copy of the insert means the
     * fix is in one place and the deadlock cannot be re-invented here.
     */
    use LoadsTaxRates;

    /**
     * @param  string|null  $connection  which connection to write on
     *
     * The connection matters for the prune tests: that command runs in its own
     * owner session and cannot see rows written inside a test's transaction —
     * so its fixtures have to go in the same way, and be cleaned up by hand.
     */
    protected function createBillingDocument(
        string $tenantId,
        string $currency = 'EUR',
        ?string $connection = null,
        bool $withTaxDetermination = false,
    ): string {
        $now = now();
        $on = DB::connection($connection);

        // The fixture's world is test (ADR 0004). A bound application
        // connection already says so; the owner connection, bound by hand to a
        // tenant at most, is told here — the column default reads it.
        if ((string) $on->selectOne("select current_setting('ventpay.livemode', true) as m")->m === '') {
            $on->statement("select set_config('ventpay.livemode', 'false', false)");
        }

        $productId = (string) Str::uuid();
        $on->table('products')->insert([
            'id' => $productId, 'tenant_id' => $tenantId, 'key' => 'p-'.Str::random(6),
            'name' => 'Teszt', 'active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $planId = (string) Str::uuid();
        $on->table('plans')->insert([
            'id' => $planId, 'tenant_id' => $tenantId, 'product_id' => $productId,
            'key' => 'pl-'.Str::random(6), 'name' => 'Teszt', 'active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $versionId = (string) Str::uuid();
        $on->table('plan_versions')->insert([
            'id' => $versionId, 'tenant_id' => $tenantId, 'plan_id' => $planId, 'version' => 1,
            'effective_from' => $now, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $customerId = (string) Str::uuid();
        $on->table('customers')->insert([
            'id' => $customerId, 'tenant_id' => $tenantId, 'external_ref' => 'c-'.Str::random(6),
            'name' => 'Teszt Ügyfél', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // WITH AN ADDRESS, and a billing profile pointing at it. Not
        // decoration: the provider's invoice schema makes the postcode, the
        // city and the street required, so a customer without them cannot be
        // invoiced at all — and a fixture that cannot be invoiced would have
        // let every fiscal test pass on a document no provider would accept.
        $addressId = (string) Str::uuid();
        $on->table('addresses')->insert([
            'id' => $addressId, 'tenant_id' => $tenantId, 'customer_id' => $customerId,
            'country' => 'HU', 'postal_code' => '1114', 'city' => 'Budapest',
            'line1' => 'Bartók Béla út 1.', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $on->table('customer_billing_profiles')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'customer_id' => $customerId,
            'currency' => $currency, 'billing_address_id' => $addressId,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $subscriptionId = (string) Str::uuid();
        $on->table('subscriptions')->insert([
            'id' => $subscriptionId, 'tenant_id' => $tenantId, 'customer_id' => $customerId,
            'plan_version_id' => $versionId, 'state' => 'active', 'currency' => $currency,
            'billing_interval' => 'month', 'interval_count' => 1, 'anchor_at' => $now,
            'current_period_start' => $now, 'current_period_end' => $now->copy()->addMonth(),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $documentId = (string) Str::uuid();
        $on->table('billing_documents')->insert([
            'id' => $documentId, 'tenant_id' => $tenantId, 'subscription_id' => $subscriptionId,
            'customer_id' => $customerId, 'status' => 'draft', 'currency' => $currency,
            'period_start' => $now, 'period_end' => $now->copy()->addMonth(),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($withTaxDetermination) {
            $this->recordTestDetermination($tenantId, $documentId, $connection);
        }

        return $documentId;
    }

    /**
     * A recorded tax determination for a document, the short way.
     *
     * NOT part of `createBillingDocument()`, and that is the point: the Tax
     * tests use these fixtures precisely to record their OWN determination,
     * and the table allows one per document — a fixture that wrote one first
     * would make every Tax test fail on a unique index instead of on what it
     * measures.
     *
     * Everything that issues a fiscal document needs one, though, because the
     * provider's schema makes the rate required on every line and this system
     * refuses to derive one from the amounts.
     */
    protected function recordTestDetermination(string $tenantId, string $documentId, ?string $connection = null): void
    {
        // rate required on every line and this system refuses to derive one
        // from the amounts. Recorded here rather than per test for the same
        // reason the address is: a document with no determination is a
        // document no invoice can be built from.
        //
        // Skipped when one already exists — the Tax tests record their own,
        // and the index is one per document.
        $on = DB::connection($connection);
        $now = now();

        if (! $on->table('tax_determinations')->where('billing_document_id', $documentId)->exists()) {
            // A rate row to cite, because the determination's own constraint
            // requires one for any non-zero rate — and correctly: a document
            // that stores a percentage instead of the row it came from cannot
            // be reconstructed years later, which is what a tax audit asks
            // for. Reused across fixtures, since the rates table has an
            // exclusion constraint on overlapping windows.
            // Through the OWNER connection, because the application role has
            // no insert on `tax_rates` and should not: one row there changes
            // every tenant's VAT. The `LoadsTaxRates` trait says the same in
            // more detail, and a test that uses both gets the rate from
            // whichever ran first.
            $rateId = DB::table('tax_rates')
                ->where('country', 'HU')->where('kind', 'standard')->value('id');

            if ($rateId === null) {
                $rateId = $this->loadTaxRate('HU', 'standard', 2_700);
            }

            $on->table('tax_determinations')->insert([
                'tax_rate_id' => $rateId,
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'billing_document_id' => $documentId,
                'treatment' => 'domestic',
                'place_of_supply' => 'HU',
                'rate_bps' => 2_700,
                'reference' => '',
                'grounds' => 'customer_declaration',
                'decided_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

    }

    /**
     * A draft that can actually be finalised: amounts on the head and one line
     * that adds up to the subtotal.
     *
     * `createBillingDocument` leaves both at zero, which is all the Tax tests
     * need. `finalize()` refuses a document whose lines do not match its head,
     * so anything that drives the real Billing path needs this instead — and
     * needs it in ONE place: the line table's column list is not the sort of
     * thing two test files should each carry a copy of.
     */
    protected function createFinalizableDocument(
        string $tenantId,
        int $total,
        int $tax,
        string $currency = 'HUF',
        bool $withTaxDetermination = true,
    ): string {
        $documentId = $this->createBillingDocument($tenantId, $currency, withTaxDetermination: $withTaxDetermination);
        $now = now();

        DB::table('billing_documents')->where('id', $documentId)->update([
            'subtotal_minor' => $total - $tax,
            'tax_minor' => $tax,
            'total_minor' => $total,
        ]);

        DB::table('billing_document_lines')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'billing_document_id' => $documentId,
            'line_number' => 1,
            'kind' => 'subscription',
            'quantity' => 1,
            'unit_amount_minor' => $total - $tax,
            'amount_minor' => $total - $tax,
            'currency' => $currency,
            'tax_amount_minor' => $tax,
            'period_start' => $now,
            'period_end' => $now->copy()->addMonth(),
            'tax_point_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $documentId;
    }
}
