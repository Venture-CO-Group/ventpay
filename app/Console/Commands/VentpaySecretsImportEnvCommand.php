<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\CredentialStatus;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Moves the deployment's environment keys into sealed rows of ONE tenant's
 * accounts (ADR 0014; owner decision 2026-12-26) — the bootstrap that makes the
 * stored key the one in force. It goes through the same Domain services as the
 * admin entry, so it has the same door: the key's world, the provider's
 * identity read for Stripe, the ring, the audit line. A stored key is never
 * overwritten (idempotent). It prints codes and ids, never a key.
 *
 * The environment keys stay as the fallback for ONE release after the import;
 * their removal is a later release (HUMAN-QUEUE #183).
 */
final class VentpaySecretsImportEnvCommand extends Command
{
    use ChoosesMode;

    /** @var array<string, string> provider name => the kind of account it is */
    private const PROVIDERS = ['stripe' => 'gateway', 'szamlazz' => 'invoicer'];

    /** @var string */
    protected $signature = 'ventpay:secrets:import-env
        {tenant : The tenant slug whose accounts the environment keys belong to}
        {--provider= : A provider name (the gateway or the invoicer; both by default)}
        {--mode= : test or live (required once live payments are on)}
        {--reason= : The reason recorded with the change}';

    /** @var string */
    protected $description = 'Seal the environment connector keys into one tenant\'s accounts (ADR 0014)';

    public function handle(TenantDirectory $directory, TenantContext $tenants, GatewayCredentials $gateways, InvoicerCredentials $invoicers): int
    {
        try {
            $mode = $this->chosenMode();
        } catch (InvalidArgumentException|LiveModeUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $providers = $this->option('provider') === null || $this->option('provider') === '' ? array_keys(self::PROVIDERS) : [(string) $this->option('provider')];

        if (array_diff($providers, array_keys(self::PROVIDERS)) !== []) {
            $this->components->error('--provider must name the gateway or the invoicer: '.implode(' or ', array_keys(self::PROVIDERS)).'.');

            return self::FAILURE;
        }

        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $reason = (string) ($this->option('reason') ?: 'Imported from the environment (ventpay:secrets:import-env).');
        $failed = false;

        $tenants->runFor($tenant->id, function () use ($tenant, $providers, $mode, $reason, $gateways, $invoicers, &$failed): void {
            foreach ($providers as $provider) {
                $failed = (self::PROVIDERS[$provider] === 'gateway'
                    ? $this->importGateway($tenant->id, $provider, $mode, $reason, $gateways)
                    : $this->importInvoicer($tenant->id, $provider, $mode, $reason, $invoicers)) || $failed;
            }
        }, $mode);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return bool whether something was refused */
    private function importGateway(string $tenantId, string $provider, Mode $mode, string $reason, GatewayCredentials $gateways): bool
    {
        $key = trim((string) Config::get($mode->isLive() ? 'ventpay.payments.stripe.live_secret' : 'ventpay.payments.stripe.secret', ''));
        $account = DB::table('gateway_accounts')->where('tenant_id', $tenantId)->where('provider', $provider)->where('livemode', $mode->isLive())->first(['id', 'credential_source']);

        return $this->import('gateway', $account, $key, $gateways->statuses(), fn (string $id, Secret $secret) => $gateways->replace($id, GatewayCredentials::API_KEY, $secret, $reason));
    }

    /** @return bool whether something was refused */
    private function importInvoicer(string $tenantId, string $provider, Mode $mode, string $reason, InvoicerCredentials $invoicers): bool
    {
        $key = trim((string) Config::get($mode->isLive() ? 'ventpay.invoicing.szamlazz.agent_key' : 'ventpay.invoicing.szamlazz.test_agent_key', ''));
        $account = DB::table('invoicer_accounts')->where('tenant_id', $tenantId)->where('provider', $provider)->where('livemode', $mode->isLive())->where('active', true)->first(['id', 'credential_source']);

        return $this->import('invoicer', $account, $key, $invoicers->statuses(), fn (string $id, Secret $secret) => $invoicers->replace($id, InvoicerCredentials::AGENT_KEY, $secret, $reason));
    }

    /**
     * @param  array<string, CredentialStatus>  $statuses  the module's own answer, per account of the bound tenant
     * @param  callable(string, Secret): mixed  $replace
     */
    private function import(string $kind, ?object $account, string $key, array $statuses, callable $replace): bool
    {
        if ($account === null) {
            $this->line("{$kind}: no active account for this world — skipped.");

            return false;
        }

        if ($key === '') {
            $this->line("{$kind} {$account->id}: no environment key — skipped.");

            return false;
        }

        $status = $statuses[(string) $account->id] ?? null;

        if ($status?->set === true) {
            $this->line("{$kind} {$account->id}: already stored — left as it is.");

            return false;
        }

        // A key that was stored and then removed leaves the account without a credential on purpose: the
        // environment key is not its own any more (ADR 0014, fail closed).
        if ($status !== null && $status->source === 'kms') {
            $this->line("{$kind} {$account->id}: removed — left as it is.");

            return false;
        }

        try {
            $replace((string) $account->id, new Secret($key));
        } catch (CredentialRejected $e) {
            $this->components->error("{$kind} {$account->id}: refused, {$e->reason}.");

            return true;
        }

        $this->line("{$kind} {$account->id}: imported.");

        return false;
    }
}
