<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Invoicing\Domain\Invoicing\FiscalExchangeRate;
use App\Modules\Ledger\Domain\Contracts\SourcedEntries;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Which quotation a fiscal document states (M6.16): the one the ledger BOOKED
 * the same event at, so the forint VAT on the invoice and in the books come
 * from one rate. While the event is not booked yet, that of its own day — the
 * day the ledger will convert it at.
 *
 * Asked of the entry first because "the day's quotation" changes during the
 * day: the MNB publishes late in the morning, and a document sent after that
 * would otherwise state another rate than an entry booked before it.
 *
 * ONE way only: an invoice sent BEFORE its event is booked keeps the quotation
 * it found, and a booking delayed past that day's publication may take the
 * newer one (HUMAN-QUEUE #191).
 */
final readonly class FiscalExchangeRates
{
    public function __construct(
        private Fx $fx,
        private FxRates $rates,
        private Currencies $currencies,
        private SourcedEntries $entries,
    ) {}

    /**
     * Null for forint, and null when no usable quotation exists. The second is
     * not decided here: a driver that issues nothing fiscal does not need one,
     * and the one that does refuses the document (`SzamlazzHuInvoicer`).
     *
     * @param  string|null  $stated  the quotation an earlier attempt of this
     *                               document already stated: a retry asks for
     *                               the same document, whatever was published since
     * @param  list<string>  $events  ids under which the ledger may have booked this document
     */
    public function for(Money $vat, string $day, ?string $stated = null, array $events = []): ?FiscalExchangeRate
    {
        if ($vat->currency->code === 'HUF') {
            return null;
        }

        $stated ??= $this->bookedAt($events);

        if ($stated !== null && ($kept = $this->rates->find($stated)) !== null) {
            return FiscalExchangeRate::of(new AppliedRate($kept->id, $kept->currency, $kept->rate, $kept->unit, $kept->quoteDate));
        }

        try {
            // Through the converter, for its rules: how old a quotation may
            // be, and who hears about it when it is not the day's own.
            $used = $this->fx->convert($vat, $this->currencies->get('HUF'), $day)->rates;
        } catch (FxRateTooOld) {
            return null;
        }

        return isset($used[0]) ? FiscalExchangeRate::of($used[0]) : null;
    }

    /** @param list<string> $events */
    private function bookedAt(array $events): ?string
    {
        foreach ($events as $event) {
            $rate = $this->entries->forSourceEvent($event)?->fxRateId;

            if ($rate !== null) {
                return $rate;
            }
        }

        return null;
    }
}
