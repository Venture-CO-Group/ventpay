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
     * @param  string|null  $connection  which connection to write on
     *
     * The connection matters for the prune tests: that command runs in its own
     * owner session and cannot see rows written inside a test's transaction —
     * so its fixtures have to go in the same way, and be cleaned up by hand.
     */
    protected function createBillingDocument(string $tenantId, string $currency = 'EUR', ?string $connection = null): string
    {
        $now = now();
        $on = DB::connection($connection);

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

        return $documentId;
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
    ): string {
        $documentId = $this->createBillingDocument($tenantId, $currency);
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
