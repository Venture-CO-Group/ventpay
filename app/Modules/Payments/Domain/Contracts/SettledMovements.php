<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Money\Currency;
use Illuminate\Support\Carbon;

/**
 * What Payments recorded as having actually moved, in one window.
 *
 * A read model, and that is the point: reconciliation needs to see payments,
 * refunds and lost disputes as one list of movements, which is not a shape
 * Payments keeps or should keep. Reaching into three of its tables from
 * another module would be the same dependency, only invisible — and it would
 * miss what the owner adds, which here is the sign: a refund and a lost
 * dispute move money the other way, and a reconciliation that sums them as
 * positives disagrees with the provider by exactly twice the refunds.
 */
interface SettledMovements
{
    /**
     * @return list<SettledMovement>
     */
    public function between(Carbon $from, Carbon $until, Currency $currency): array;

    /**
     * The currencies this tenant has actually settled anything in.
     *
     * Asked for by the nightly run, which would otherwise walk the provider's
     * entire ledger once per registered currency per tenant — for balances
     * that do not exist. It belongs here rather than in the caller because the
     * answer is a fact about Payments' own rows, and a console command reading
     * the `payments` table directly is the module boundary crossed where no
     * import check would see it.
     *
     * @return list<Currency>
     */
    public function currenciesUsed(): array;
}
