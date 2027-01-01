<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use Ramsey\Uuid\Uuid;

/**
 * The `token_package.*` events a token-package document produces (M6.4b).
 *
 * The ledger books a token document from these, and steps aside for the
 * document's own `billing_document.*` events (`ledger_scope`). Their ids are
 * DETERMINISTIC — one per document and event — for the same reason the void's
 * is: the ledger posts idempotently on the source event id, and a replay must
 * not book a sale twice.
 */
final class TokenPackageEvents
{
    public const LEDGER_SCOPE = 'token_package';

    /** Fixed forever: changing it would let a replay book every sale twice. */
    private const NAMESPACE = '0193f9a0-3c5e-7d21-8b4f-2a6e9c1d7f53';

    public static function idFor(string $event, string $documentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, $event.':'.$documentId)->toString();
    }

    /**
     * @param  object{token_package_id: string, token_product_key: string, token_count: int|string, token_expires_after_days: int|string|null}  $line
     * @return array<string, mixed>
     */
    public static function purchased(DocumentRef $document, object $line, string $occurredAt): array
    {
        if (! in_array($document->total->currency->code, TokenPackages::CURRENCIES, true)) {
            // The emitter's own refusal, not only the Catalog's: the ledger
            // would book the sale whatever currency it named.
            throw new \InvalidArgumentException("Billing document {$document->id} sells tokens in {$document->total->currency->code}; packages are sold in ".implode(' or ', TokenPackages::CURRENCIES).'.');
        }

        return [
            'billing_document_id' => $document->id,
            'customer_id' => $document->customerId,
            'package_id' => (string) $line->token_package_id,
            'product_key' => (string) $line->token_product_key,
            'token_count' => (int) $line->token_count,
            'expires_after_days' => $line->token_expires_after_days === null ? null : (int) $line->token_expires_after_days,
            // The ledger's roles: gross to the receivable, net to the
            // liability, tax to the authority.
            'total_minor' => $document->total->amountMinor,
            'tax_minor' => $document->tax->amountMinor,
            'currency' => $document->total->currency->code,
            'occurred_at' => $occurredAt,
        ];
    }

    /**
     * @param  object{token_package_id: string}  $line
     * @return array<string, mixed>
     */
    public static function voided(DocumentRef $document, object $line): array
    {
        $void = VoidEvent::payload($document, 'token_package');

        return [
            'billing_document_id' => $document->id,
            'package_id' => (string) $line->token_package_id,
            'currency' => $void['currency'],
            'ledger_outstanding_minor' => $void['ledger_outstanding_minor'],
            'ledger_outstanding_tax_minor' => $void['ledger_outstanding_tax_minor'],
            'ledger_fx_as_of' => $void['ledger_fx_as_of'],
        ];
    }
}
