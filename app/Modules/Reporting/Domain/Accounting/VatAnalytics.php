<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\RecordedDetermination;

/**
 * Output VAT and the revenue it sits on, by rate, country, treatment (OSS,
 * reverse charge …) — a BREAKDOWN OF THE LEDGER, not a second calculation.
 *
 * Every figure is a ledger posting (the forint column fixed when the entry was
 * booked), assigned WHOLE to the bucket of the document it belongs to: a
 * document's tax determination decides the bucket, nothing is split, nothing
 * is rounded. So the parts add up to the ledger total bit for bit by
 * construction, and the ledger's own total is carried beside them
 * (`ledgerVat`, `ledgerNet`) so a reader — and a test — can see that they do.
 *
 * What the ledger booked for a document with no recorded determination, or
 * for no document at all, is one more bucket (`unclassified`) and never
 * dropped.
 */
final readonly class VatAnalytics
{
    /**
     * @param  list<VatBucket>  $buckets  ordered by treatment, country, rate
     */
    public function __construct(
        public array $buckets,
        /** The ledger's output VAT account total for the window. */
        public Money $ledgerVat,
        /** The ledger's revenue total for the window. */
        public Money $ledgerNet,
        /**
         * Documents whose VAT was reversed but whose base cannot be tied to that
         * reversal exactly: their VAT is in the figures, their base is as booked,
         * and every output says so.
         *
         * @var list<string>
         */
        public array $undeterminable = [],
    ) {}

    /**
     * Groups the postings. Pure: the same input, the same buckets.
     *
     * @param  list<DocumentPosting>  $vat  credits less debits on the VAT account, per document
     * @param  list<DocumentPosting>  $revenue  the same on the revenue accounts
     * @param  array<string, RecordedDetermination>  $determinations  by billing document id
     * @param  list<string>  $undeterminable  documents whose base cannot be determined
     */
    public static function build(array $vat, array $revenue, array $determinations, Money $ledgerVat, Money $ledgerNet, Currency $book, array $undeterminable = []): self
    {
        /** @var array<string, array{treatment: string, country: ?string, rate: ?int, net: int, vat: int, documents: array<string, true>}> $cells */
        $cells = [];

        $place = function (?string $documentId, int $net, int $vatMinor) use (&$cells, $determinations): void {
            $determination = $documentId === null ? null : ($determinations[$documentId] ?? null);

            $treatment = $determination?->treatment->value ?? VatBucket::UNCLASSIFIED;
            $country = $determination?->placeOfSupply;
            $rate = $determination?->rateBps;
            $key = $treatment.'|'.($country ?? '-').'|'.($rate ?? '-');

            $cells[$key] ??= ['treatment' => $treatment, 'country' => $country, 'rate' => $rate, 'net' => 0, 'vat' => 0, 'documents' => []];
            $cells[$key]['net'] += $net;
            $cells[$key]['vat'] += $vatMinor;
            // An entry that names no document is booked here but is NOT a document.
            if ($documentId !== null) {
                $cells[$key]['documents'][$documentId] = true;
            }
        };

        foreach ($revenue as $posting) {
            $place($posting->documentId, $posting->hufMinor, 0);
        }

        foreach ($vat as $posting) {
            $place($posting->documentId, 0, $posting->hufMinor);
        }

        ksort($cells);

        $buckets = [];

        foreach ($cells as $cell) {
            $buckets[] = new VatBucket(
                $cell['treatment'],
                $cell['country'],
                $cell['rate'],
                Money::of($cell['net'], $book),
                Money::of($cell['vat'], $book),
                count($cell['documents']),
            );
        }

        return new self($buckets, $ledgerVat, $ledgerNet, $undeterminable);
    }

    public function totalVat(): int
    {
        return array_sum(array_map(fn (VatBucket $b): int => $b->vat->amountMinor, $this->buckets));
    }

    public function totalNet(): int
    {
        return array_sum(array_map(fn (VatBucket $b): int => $b->net->amountMinor, $this->buckets));
    }

    /** The ledger's VAT less the buckets' — zero, or the report says there is a gap. */
    public function vatDifference(): int
    {
        return $this->ledgerVat->amountMinor - $this->totalVat();
    }

    public function netDifference(): int
    {
        return $this->ledgerNet->amountMinor - $this->totalNet();
    }

    public function agreesWithLedger(): bool
    {
        return $this->vatDifference() === 0 && $this->netDifference() === 0;
    }

    /**
     * @return array<string, array{net: int, vat: int}> by treatment
     */
    public function byTreatment(): array
    {
        return $this->roll(fn (VatBucket $b): string => $b->treatment);
    }

    /**
     * @return array<string, array{net: int, vat: int}> by place of supply (`-` when none)
     */
    public function byCountry(): array
    {
        return $this->roll(fn (VatBucket $b): string => $b->country ?? '-');
    }

    /**
     * @return array<string, array{net: int, vat: int}> by rate in basis points (`-` when none)
     */
    public function byRate(): array
    {
        return $this->roll(fn (VatBucket $b): string => $b->rateBps === null ? '-' : (string) $b->rateBps);
    }

    /**
     * @param  callable(VatBucket): string  $key
     * @return array<string, array{net: int, vat: int}>
     */
    private function roll(callable $key): array
    {
        $rolled = [];

        foreach ($this->buckets as $bucket) {
            $k = $key($bucket);
            $rolled[$k] ??= ['net' => 0, 'vat' => 0];
            $rolled[$k]['net'] += $bucket->net->amountMinor;
            $rolled[$k]['vat'] += $bucket->vat->amountMinor;
        }

        ksort($rolled);

        return $rolled;
    }
}
