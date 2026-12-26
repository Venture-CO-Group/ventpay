<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\RecordedDetermination;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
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
        private AuditLog $audit,
        private CurrentActor $actors,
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

        // Two arms below are defence in depth and cannot be reached from the
        // engine: `null` grounds on a decided determination is refused by the
        // TaxDecision constructor, and an undecided treatment with a place of
        // supply by the review_undecided CHECK. Both survive mutation for that
        // reason — said here so the next person measuring does not go looking
        // for the test that should not exist.
        return match ($decision->grounds) {
            DecisionGrounds::Evidence => $decision->evidence !== [],
            // The customer's own word, which stands only where no evidence
            // rule binds it: the home country, or outside the Union. A
            // determination claiming it for another member state is claiming an
            // exemption that does not exist there.
            //
            // Outside the Union this is still a legitimate ground for a
            // BUSINESS customer (its own rules, HUMAN-QUEUE #46). For a
            // consumer the engine never produces a decided determination on
            // this ground any more (2026-10-01): its one-independent-evidence
            // gate means a decided outside-Union consumer determination always
            // carries DecisionGrounds::Evidence instead. This check stays
            // permissive by place of supply alone — narrowing it to "business
            // only" would require the recorder to re-derive a business/consumer
            // distinction the decision itself does not carry, which is exactly
            // the inference this class exists to avoid (see the class docblock).
            DecisionGrounds::CustomerDeclaration => $decision->placeOfSupply === $this->homeCountry()
                || ! $this->inUnion($decision->placeOfSupply),
            null => false,
            DecisionGrounds::VerifiedVatNumber => $this->verificationSupports($decision),
            // The home country, checked against the same configuration the
            // engine read. A decision claiming this ground for anywhere else
            // is claiming a shortcut that does not exist.
            DecisionGrounds::DomesticVatNumber => $decision->placeOfSupply === $this->homeCountry(),
        };
    }

    private function homeCountry(): string
    {
        return CountryCode::parse((string) Config::get('ventpay.tax.home_country'))->value;
    }

    private function inUnion(?string $country): bool
    {
        /** @var list<string> $states */
        $states = Config::get('ventpay.tax.eu_member_states', []);

        return $country !== null && in_array($country, $states, true);
    }

    /**
     * Whether the cited verification actually supports this decision.
     *
     * Read inside the same transaction as the insert, so a row that passes the
     * check cannot be gone by the time the determination lands. The insert
     * happens first and this runs after it — a failure here rolls both back,
     * which is what makes "the grounds are there" true of what is committed.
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

    public function record(?string $billingDocumentId, TaxDecision $decision): string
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

            // The audit row, because the platform rule is that every domain
            // write leaves one — and this module had none at all. The tables
            // are append-only and tenant-scoped, which answers "what" and
            // "whose"; it does not answer WHO, and this is the module whose
            // rows a tax authority reads.
            //
            // The VAT number is deliberately not in it: it identifies a sole
            // trader (HUMAN-QUEUE #47), and the determination cites the
            // verification row that holds it.
            $this->audit->record(
                action: 'tax.determined',
                resourceType: 'tax_determination',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'billing_document_id' => $billingDocumentId,
                    'treatment' => $decision->treatment->value,
                    'place_of_supply' => $decision->placeOfSupply,
                    'rate_bps' => $decision->rateBps,
                    'grounds' => $decision->grounds?->value,
                    'review_reason' => $decision->reviewReason?->value,
                ],
            );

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

    public function forDocument(string $billingDocumentId): ?RecordedDetermination
    {
        $row = $this->database->connection()
            ->table('tax_determinations')
            ->where('billing_document_id', $billingDocumentId)
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->recorded($row);
    }

    public function forDocuments(array $billingDocumentIds): array
    {
        $ids = array_values(array_unique(array_filter($billingDocumentIds, fn (string $id): bool => Str::isUuid($id))));

        if ($ids === []) {
            return [];
        }

        $found = [];

        foreach (array_chunk($ids, 1_000) as $chunk) {
            $rows = $this->database->connection()
                ->table('tax_determinations')
                ->whereIn('billing_document_id', $chunk)
                ->get();

            foreach ($rows as $row) {
                $found[(string) $row->billing_document_id] = $this->recorded($row);
            }
        }

        return $found;
    }

    private function recorded(object $row): RecordedDetermination
    {
        return new RecordedDetermination(
            treatment: TaxTreatment::from((string) $row->treatment),
            rateBps: (int) $row->rate_bps,
            reference: (string) $row->reference,
            placeOfSupply: $row->place_of_supply === null ? null : trim((string) $row->place_of_supply),
        );
    }
}
