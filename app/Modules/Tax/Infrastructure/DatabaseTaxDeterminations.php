<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\TaxDecision;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LogicException;

/**
 * The decision, and the grounds it rested on, written down once.
 *
 * The evidence goes in with it and in the same transaction. A determination
 * whose evidence rows failed to write is worse than no record at all: it states
 * a place of supply with nothing behind it, and it is the row an auditor would
 * read as the answer.
 */
final readonly class DatabaseTaxDeterminations implements TaxDeterminations
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    /**
     * Whether the cited verification actually supports this decision.
     *
     * Read inside the caller's transaction, so it cannot change between the
     * check and the insert.
     */
    private function verificationSupports(TaxDecision $decision): bool
    {
        if ($decision->viesCheckId === null) {
            return false;
        }

        $check = $this->database->connection()
            ->table('vies_checks')
            ->where('id', $decision->viesCheckId)
            ->first();

        return $check !== null
            && (bool) $check->valid
            && (string) $check->country === $decision->placeOfSupply;
    }

    public function record(string $billingDocumentId, TaxDecision $decision): string
    {
        $id = (string) Str::uuid();
        $tenantId = $this->tenants->id();
        $now = Date::now();

        $this->database->connection()->transaction(function () use ($id, $tenantId, $billingDocumentId, $decision, $now): void {
            $this->database->connection()->table('tax_determinations')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'billing_document_id' => $billingDocumentId,
                'treatment' => $decision->treatment->value,
                'place_of_supply' => $decision->placeOfSupply,
                'tax_rate_id' => $decision->taxRateId,
                'rate_bps' => $decision->rateBps,
                'vies_check_id' => $decision->viesCheckId,
                'reference' => $decision->treatment->reference(),
                'review_reason' => $decision->reviewReason?->value,
                'decided_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($decision->evidence === []) {
                if ($decision->treatment->isDecided()
                    && $decision->placeOfSupply !== null
                    // A confirmed VAT number is grounds on its own — that is
                    // the engine's own rule, and without this the engine's
                    // ordinary reverse-charge output would throw here.
                    //
                    // Confirmed, and for this country. The foreign key only
                    // says the row exists and belongs to this tenant; it says
                    // nothing about what the row CONTAINS, and a citation of a
                    // German check that came back invalid would otherwise pass
                    // as grounds for a zero-rated Austrian supply. The guard
                    // exists because "the engine would not do that" is not a
                    // property of the table — and it was making exactly that
                    // assumption one level down.
                    && ! $this->verificationSupports($decision)) {
                    // A decision that names a place of supply with nothing
                    // behind it is the row an audit reads as the answer. The
                    // engine will not produce one — it refuses first — and this
                    // is the guard for the caller that builds a decision by
                    // hand, because "the engine would not do that" is not a
                    // property of the table.
                    throw new LogicException(
                        'A tax determination naming a place of supply must carry the evidence for it. '
                        .'Recording the conclusion without its grounds is worse than recording nothing.'
                    );
                }

                return;
            }

            $this->database->connection()->table('tax_evidences')->insert(array_map(
                fn (Evidence $evidence): array => [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'tax_determination_id' => $id,
                    'kind' => $evidence->kind->value,
                    'country' => $evidence->country,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $decision->evidence,
            ));
        });

        return $id;
    }
}
