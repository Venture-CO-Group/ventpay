<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Platform\Domain\Authorization\RoleLimit;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Facades\Config;

/**
 * What the refund and credit dialogs tell the person about their own limits,
 * formatted by the backend (the screen computes no money). A hint, not a
 * check: `AuthorizeSensitiveOperation` decides on every submit. Call it bound
 * to the tenant — the limits are tenant-scoped.
 */
final readonly class MoneyActionLimitView
{
    public function __construct(
        private RoleLimits $limits,
        private Currencies $currencies,
    ) {}

    /**
     * @param  list<string>  $roles
     * @return array{perTransaction: string|null, daily: string|null, remainingToday: string|null, threshold: string}
     *                                                                                                                null figures: no amount limit (the owner)
     */
    public function for(array $roles, string $subject, string $locale): array
    {
        $huf = $this->currencies->get(RoleLimit::CURRENCY);
        $limit = $this->limits->effective($roles);
        $threshold = Money::of((int) Config::get('ventpay.identity.step_up.threshold_minor'), $huf)->displayIn($locale);

        if ($limit === null) {
            return ['perTransaction' => null, 'daily' => null, 'remainingToday' => null, 'threshold' => $threshold];
        }

        $remaining = max(0, $limit->dailyMinor - $this->limits->usedToday($subject));

        return [
            'perTransaction' => Money::of($limit->perTransactionMinor, $huf)->displayIn($locale),
            'daily' => Money::of($limit->dailyMinor, $huf)->displayIn($locale),
            'remainingToday' => Money::of($remaining, $huf)->displayIn($locale),
            'threshold' => $threshold,
        ];
    }
}
