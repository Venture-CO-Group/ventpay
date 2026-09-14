<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\TaxDecision;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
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
     * Whether what the decision says established it is actually there.
     *
     * Asks the decision which ground it stood on rather than guessing. Guessing
     * was the bug: it could only look for evidence rows or a verification, and
     * an unverified domestic VAT number leaves neither — so the engine's
     * ordinary domestic output was refused here.
     *
     * Unconditionally, which is the second half of the same lesson. Called only
     * when the evidence list was empty — which is how it was first written —
     * the check never ran on an ordinary invoice: a reverse-charge decision
     * that also carried an indication or two skipped it entirely, and with it
     * the requirement that the cited verification be valid and for the right
     * country. The guard existed and did not apply where it mattered.
     */
    private function groundsHold(TaxDecision $decision): bool
    {
        if ($decision->placeOfSupply === null || ! $decision->treatment->isDecided()) {
            return true;
        }

        return match ($decision->grounds) {
            DecisionGrounds::Evidence => $decision->evidence !== [],
            null => false,
            DecisionGrounds::VerifiedVatNumber => $this->verificationSupports($decision),
            // The home country, checked against the same configuration the
            // engine read. A decision claiming this ground for anywhere else
            // is claiming a shortcut that does not exist.
            DecisionGrounds::DomesticVatNumber => $decision->placeOfSupply
                === CountryCode::parse((string) Config::get('ventpay.tax.home_country'))->value,
        };
    }

    /**
     * Whether the cited verification actually supports this decision.
     *
     * Read inside the caller's transaction, so it cannot change between the
     * check and the insert.
     */
    private function verificationSupports(TaxDecision $decision): bool
    {
        if ($decision->viesCheckId === null) {
            // A fast path, not a guard: the query below would find nothing for
            // a null id and reach the same answer. Said out loud because a
            // mutation that deletes these three lines changes no behaviour, and
            // the next person to measure coverage here should not spend time
            // hunting for the missing test.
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
                'grounds' => $decision->grounds?->value,
                'decided_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (! $this->groundsHold($decision)) {
                throw new LogicException(
                    'A tax determination naming a place of supply must carry the grounds it stood on. '
                    .'Recording the conclusion without them is worse than recording nothing.'
                );
            }

            if ($decision->evidence === []) {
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
