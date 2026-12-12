<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * The merchant invoicer keys by the secrets key that sealed them (HUMAN-QUEUE
 * #155 (a)): current, previous (still opens), unknown (nothing configured can
 * open it). Every tenant, both worlds, each bound in turn — under FORCE RLS
 * even the owner sees a tenant's rows only with it bound. Key ids are
 * fingerprints; no key and no secret is ever read here.
 */
trait CountsMerchantSecretKeys
{
    /**
     * @return array{current: int, previous: int, unknown: int, by_key: array<string, array{class: string, rows: int}>}
     */
    private function merchantSecretKeyCounts(MerchantSecretBox $box): array
    {
        $tenants = app(TenantDirectory::class);
        $context = app(TenantContext::class);
        $previous = $box->previousKeyIds();
        $totals = ['current' => 0, 'previous' => 0, 'unknown' => 0, 'by_key' => []];

        foreach ($tenants->all() as $tenant) {
            foreach (Mode::cases() as $mode) {
                /** @var array<string, int> $counts */
                $counts = $context->runFor($tenant->id, fn (): array => app(MerchantInvoicers::class)->keyIdCounts(), $mode);

                foreach ($counts as $keyId => $rows) {
                    $class = match (true) {
                        $keyId === $box->keyId() => 'current',
                        in_array($keyId, $previous, true) => 'previous',
                        default => 'unknown',
                    };

                    $totals[$class] += $rows;
                    $totals['by_key'][$keyId] = [
                        'class' => $class,
                        'rows' => ($totals['by_key'][$keyId]['rows'] ?? 0) + $rows,
                    ];
                }
            }
        }

        return $totals;
    }
}
