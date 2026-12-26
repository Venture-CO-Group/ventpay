<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Record a family application's ventSSO client in ventPay (Vemoa M3.4,
 * 2026-10-23): which tenant it acts for, what it may do here (scopes) and
 * whose customers are its own (the pinned `customer_ref` prefix).
 *
 * The credential is ventSSO's; nothing secret is asked for or printed. A new
 * client is `pending_ventsso` until `--attest` — the owner's word that the
 * ventSSO client exists and carries this tenant's `tenant_id` claim — and
 * until then its tokens are refused (ADR 0003 §2). Re-running with
 * `--attest` attests a client already on record; it never changes the scopes
 * or the prefix of one (that is a revoke and a new registration, audited).
 *
 * `--reader` (2026-12-26): a strictly read-only companion on a prefix another
 * client of the tenant already OWNS — ventSSO reading the licences of
 * ventHub's `venthub:` customers. Read scopes only, a live owner required,
 * never promoted to owner (`PrefixRole`).
 *
 * Runs as the system, which `Authorization::require()` trusts: whoever runs
 * a command already holds the platform's secrets.
 */
final class VentpayRegisterServiceClientCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:register-service-client
        {tenant : The tenant slug}
        {client_id : The ventSSO client id (the `sub` of its client_credentials tokens)}
        {--name= : How ventPay calls it}
        {--prefix= : The customer_ref prefix it owns (required), e.g. vemoa}
        {--scope=* : A ventPay scope it may use; repeat for several}
        {--plan=* : A plan id it is limited to; none means every plan}
        {--reader : A read-only companion of the live owner of the prefix: *.read scopes only, never writes}
        {--attest : The ventSSO credential exists: let its tokens in}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Record a family app\'s ventSSO service client: scopes, pinned customer_ref prefix, attestation';

    public function handle(TenantDirectory $directory, TenantContext $tenants, ServiceClients $clients): int
    {
        $mode = $this->chosenMode();
        $slug = (string) $this->argument('tenant');
        $clientId = (string) $this->argument('client_id');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $prefix = $this->option('prefix');

        if (! is_string($prefix) || $prefix === '') {
            $this->components->error('A service client needs its own customer_ref prefix (--prefix).');

            return self::FAILURE;
        }

        $name = $this->option('name');
        /** @var list<string> $scopes */
        $scopes = array_values(array_map('strval', (array) $this->option('scope')));
        /** @var list<string> $plans */
        $plans = array_values(array_map('strval', (array) $this->option('plan')));
        $role = $this->option('reader') === true ? PrefixRole::Reader : PrefixRole::Owner;

        try {
            $outcome = $tenants->runFor($tenant->id, function () use ($clients, $clientId, $name, $scopes, $prefix, $plans, $role): string {
                $registered = 'already on record';

                try {
                    $clients->register(
                        $clientId,
                        is_string($name) && $name !== '' ? $name : $clientId,
                        $scopes,
                        $prefix,
                        $plans === [] ? null : $plans,
                        'cli',
                        $role,
                    );
                    $registered = 'registered';
                } catch (ServiceClientAlreadyRegistered) {
                    // Re-run for --attest: the row stands as it was recorded —
                    // said out loud when the options asked for something else.
                    $recorded = $clients->find($clientId);
                    $sameScopes = array_values(array_unique($scopes)) === $recorded->scopes;

                    if (! $sameScopes || $recorded->customerRefPrefix !== $prefix || $recorded->prefixRole !== $role || ($plans === [] ? null : $plans) !== $recorded->planAllowList) {
                        $this->components->warn('The client is already on record with other scopes, prefix, role or plans; they are unchanged. Revoke and register again to change them.');
                    }
                }

                if ($this->option('attest') === true) {
                    $clients->attestCredential($clientId, 'cli');
                }

                $status = $clients->find($clientId)->credentialStatus;

                $reader = $clients->find($clientId)->isPrefixReader() ? ' (read-only)' : '';

                return $registered.$reader.', '.($status === CredentialStatus::Active ? 'active' : 'pending attestation');
            }, $mode);
        } catch (InvalidArgumentException|CustomerRefPrefixTaken|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$this->inMode($slug, $mode)}: service client '{$clientId}' {$outcome}.");

        return self::SUCCESS;
    }
}
