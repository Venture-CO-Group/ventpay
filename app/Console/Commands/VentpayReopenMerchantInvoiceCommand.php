<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The way out for a merchant document the provider rejected or the retries
 * gave up on (ADR 0012 8.): a person looked at it, fixed what was wrong, and
 * puts it back. With a reason and a name — audited; never automatic, because a
 * rejection is final until somebody understands it.
 */
final class VentpayReopenMerchantInvoiceCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:reopen-merchant-invoice
        {tenant : The tenant slug}
        {document : The merchant fiscal document id}
        {--reason= : Why (required)}
        {--operator= : Who (required)}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Put a failed or abandoned merchant invoice back in the queue (with a reason and an operator)';

    public function handle(TenantDirectory $directory, TenantContext $tenants, MerchantFiscalIssuance $issuance): int
    {
        $mode = $this->chosenMode();
        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        try {
            $tenants->runFor($tenant->id, fn () => $issuance->reopen((string) $this->argument('document'), (string) $this->option('reason'), (string) $this->option('operator')), $mode);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The document is back in the queue; the next sweep issues it.');

        return self::SUCCESS;
    }
}
