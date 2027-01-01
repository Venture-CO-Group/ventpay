<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentSource;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Billing\Domain\Documents\TokenPackageSale;
use App\Modules\Billing\Domain\Orders\OrderKeyReused;
use App\Modules\Billing\Domain\TokenPackageNotSellable;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Token-package documents on PostgreSQL (M6.4b PR 3).
 *
 * The same shape as a document the billing run raises — draft, head and line,
 * the tax determination beside it, the audit row — with the differences a
 * one-off sale needs: no subscription, the day of supply as its period, the
 * package's rate kind, and a snapshot of the package on the line.
 */
final readonly class DatabaseTokenPackageDocuments implements TokenPackageDocuments
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Tenants $tenantSettings,
        private Customers $customers,
        private TokenPackages $packages,
        private DocumentTax $tax,
        private TaxDeterminations $determinations,
        private DocumentRows $rows,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function open(string $documentId, string $customerId, string $packageId): DocumentRef
    {
        if (! Str::isUuid($documentId)) {
            throw new InvalidArgumentException('A billing document id is a UUID.');
        }

        // Before anything about the package: a retry of a sale that went
        // through returns it, even if the package has since gone off sale.
        $existing = $this->existing($documentId, $customerId, $packageId);

        if ($existing !== null) {
            return $existing;
        }

        // From the Catalog, now — never from what the caller holds.
        $package = $this->packages->package($packageId);

        $this->assertSellable($package);

        $this->customers->assertWritable($customerId);

        $orderedAt = Date::now()->utc();
        // The day of supply, in the tenant's zone: [now, the next local
        // midnight). `SupplyDate` reads the last day of the period, which is
        // today there — also when it is still yesterday in UTC.
        $zone = $this->tenantSettings->timezone();
        $supplyEnds = $orderedAt->copy()->setTimezone($zone)->addDay()->startOfDay()->utc();
        $price = $package->price;

        // Asked BEFORE the transaction, as the cycle does: a VIES check for a
        // cross-border business must not hold a row lock.
        $assessed = $this->tax->assess(
            $customerId,
            $price,
            [['amount' => $price, 'tax_point_at' => $orderedAt]],
            $supplyEnds,
            $orderedAt,
            $package->taxRateKind,
        );

        $total = $price->plus($assessed->tax);

        try {
            $this->database->connection()->transaction(function () use ($documentId, $customerId, $package, $orderedAt, $supplyEnds, $price, $assessed, $total): void {
                // Held while the document is written, so a forget cannot land
                // between the check above and the insert.
                $this->customers->assertWritable($customerId);

                // Read again under the transaction: the tax was assessed
                // outside it, and a package taken off sale in between must not
                // be sold at what was read before. An unlocked read NARROWS the
                // window rather than closing it — a deactivation committing
                // after this line still lets this sale through, which the
                // contract accepts ("orders already placed are not touched").
                // The price and kind comparison is a backstop: a published
                // package is frozen by trigger, so it cannot differ today.
                $current = $this->packages->package($package->id);
                $this->assertSellable($current);

                if (! $current->price->equals($price) || $current->taxRateKind !== $package->taxRateKind) {
                    throw TokenPackageNotSellable::of($package->id);
                }

                $now = Date::now();

                $this->table('billing_documents')->insert([
                    'id' => $documentId,
                    'tenant_id' => $this->tenants->id(),
                    'subscription_id' => null,
                    'customer_id' => $customerId,
                    'source' => DocumentSource::TokenPackage->value,
                    'tax_rate_kind' => $package->taxRateKind,
                    'status' => DocumentStatus::Draft->value,
                    'currency' => $price->currency->code,
                    'period_start' => $orderedAt,
                    'period_end' => $supplyEnds,
                    'subtotal_minor' => $price->amountMinor,
                    'discount_minor' => 0,
                    'tax_minor' => $assessed->tax->amountMinor,
                    'total_minor' => $total->amountMinor,
                    'tax_review_reason' => $assessed->reviewReason,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->table('billing_document_lines')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'billing_document_id' => $documentId,
                    'line_number' => 1,
                    'kind' => LineKind::TokenPackage->value,
                    'quantity' => 1,
                    'unit_amount_minor' => $price->amountMinor,
                    'amount_minor' => $price->amountMinor,
                    'currency' => $price->currency->code,
                    'tax_rate_id' => $assessed->decision?->taxRateId,
                    'tax_amount_minor' => $assessed->lineTax(0),
                    'period_start' => $orderedAt,
                    'period_end' => $supplyEnds,
                    'tax_point_at' => $orderedAt,
                    'token_package_id' => $package->id,
                    'token_product_key' => $package->productKey,
                    'token_count' => $package->tokenCount,
                    'token_expires_after_days' => $package->expiresAfterDays,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($assessed->decision !== null) {
                    $this->determinations->record($documentId, $assessed->decision);
                }

                $this->audit->record(
                    action: 'billing_document.raised',
                    resourceType: 'billing_document',
                    resourceId: $documentId,
                    actor: $this->actors->actor(),
                    changes: [
                        'source' => DocumentSource::TokenPackage->value,
                        'token_package_id' => $package->id,
                        'token_count' => $package->tokenCount,
                        'tax_rate_kind' => $package->taxRateKind,
                        'total_minor' => $total->amountMinor,
                        'tax_minor' => $assessed->tax->amountMinor,
                        'tax_review_reason' => $assessed->reviewReason,
                        'currency' => $price->currency->code,
                    ],
                );
            });
        } catch (UniqueConstraintViolationException) {
            // The same id raced in from a retry. Whoever won, the document is
            // there now — the same one, or the check below says why not.
            return $this->existing($documentId, $customerId, $packageId)
                ?? throw new InvalidArgumentException("Billing document {$documentId} could not be raised.");
        }

        return $this->rows->toRef($this->table('billing_documents')->where('id', $documentId)->first()
            ?? throw new InvalidArgumentException("Billing document {$documentId} vanished after it was raised."));
    }

    public function sale(string $documentId): ?TokenPackageSale
    {
        if (! Str::isUuid($documentId)) {
            return null;
        }

        $row = $this->table('billing_documents')
            ->where('id', $documentId)
            ->where('source', DocumentSource::TokenPackage->value)
            ->first();

        if ($row === null) {
            return null;
        }

        $line = $this->table('billing_document_lines')
            ->where('billing_document_id', $documentId)
            ->where('kind', LineKind::TokenPackage->value)
            ->first(['token_package_id', 'token_product_key', 'token_count', 'token_expires_after_days']);

        if ($line === null) {
            throw new InvalidArgumentException("Billing document {$documentId} sells tokens but has no token line.");
        }

        return new TokenPackageSale(
            document: $this->rows->toRef($row),
            packageId: (string) $line->token_package_id,
            productKey: (string) $line->token_product_key,
            tokenCount: (int) $line->token_count,
            expiresAfterDays: $line->token_expires_after_days === null ? null : (int) $line->token_expires_after_days,
            taxReviewReason: $row->tax_review_reason === null ? null : (string) $row->tax_review_reason,
        );
    }

    private function assertSellable(TokenPackageRef $package): void
    {
        if (! $package->isSellable()) {
            throw TokenPackageNotSellable::of($package->id);
        }

        if (! in_array($package->price->currency->code, TokenPackages::CURRENCIES, true)) {
            throw TokenPackageNotSellable::currency($package->id, $package->price->currency->code);
        }
    }

    /**
     * The document already raised under this id — if it is this sale.
     */
    private function existing(string $documentId, string $customerId, string $packageId): ?DocumentRef
    {
        $row = $this->table('billing_documents')->where('id', $documentId)->first();

        if ($row === null) {
            return null;
        }

        $line = $this->table('billing_document_lines')->where('billing_document_id', $documentId)->first(['token_package_id']);

        if ((string) $row->source !== DocumentSource::TokenPackage->value
            || (string) $row->customer_id !== $customerId
            || $line === null
            || (string) $line->token_package_id !== $packageId) {
            throw OrderKeyReused::forAnotherSale();
        }

        return $this->rows->toRef($row);
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
