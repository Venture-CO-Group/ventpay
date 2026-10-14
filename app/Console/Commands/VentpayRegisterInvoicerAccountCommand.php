<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Record the invoicer account one world of a tenant issues through, and make
 * it the active one (A3, ADR 0004 §11).
 *
 * The account is whatever the world's driver is: in test the Számlázz.hu test
 * account once `SZAMLAZZ_TEST_AGENT_KEY` is set (the NullInvoicer before), in
 * live the configured driver behind INVOICING_LIVE. A NULL account steps down
 * for the first real one; a real one is never re-pointed here (HUMAN-QUEUE #95:
 * one credential per install, so two rows of one provider are one account).
 */
final class VentpayRegisterInvoicerAccountCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:register-invoicer-account
        {tenant : The tenant slug}
        {--name= : How the connector screen calls it}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Record and activate the invoicer account a tenant issues through, for one world';

    public function handle(TenantDirectory $directory, TenantContext $tenants, AuditLog $audit): int
    {
        $mode = $this->chosenMode();
        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $driver = InvoicerFactory::driverFor($mode);

        if ($mode->isLive() && $driver !== 'null' && Config::get('ventpay.live.invoicing') !== true) {
            $this->components->error("The live world issues through {$driver} only with INVOICING_LIVE=true.");

            return self::FAILURE;
        }

        $outcome = $tenants->runFor($tenant->id, fn (): string => DB::transaction(
            fn (): string => $this->register($tenant->id, $driver, $mode, $audit),
        ), $mode);

        $this->components->info("{$this->inMode($slug, $mode)}: {$driver} invoicer account {$outcome}.");

        return self::SUCCESS;
    }

    private function register(string $tenantId, string $driver, Mode $mode, AuditLog $audit): string
    {
        $live = $mode->isLive();
        $now = Carbon::now();
        $accounts = DB::table('invoicer_accounts')->where('livemode', $live)->lockForUpdate()->get(['id', 'provider', 'active']);
        $target = $accounts->firstWhere('provider', $driver);
        $created = false;

        if ($target === null) {
            $id = (string) Str::uuid();
            $name = $this->option('name');
            DB::table('invoicer_accounts')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'provider' => $driver, 'active' => false, 'livemode' => $live,
                'display_name' => is_string($name) && $name !== '' ? Str::limit($name, 120, '') : ($live ? 'Számlázó' : 'Számlázó (teszt)'),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $target = (object) ['id' => $id, 'provider' => $driver, 'active' => false];
            $created = true;

            $audit->record(
                action: 'invoicer_account.registered',
                resourceType: 'invoicer_account',
                resourceId: $id,
                actor: AuditActor::system(),
                changes: ['provider' => $driver, 'livemode' => $live],
            );
        }

        if ((bool) $target->active) {
            return $created ? 'registered' : 'already active';
        }

        $active = $accounts->firstWhere('active', true);

        if ($active !== null && (string) $active->provider !== 'null') {
            // A real account is active: moving off it is the owner's switch on
            // the connector screen, with a reason — not a side effect here.
            return ($created ? 'registered' : 'on record').', not activated: a '.$active->provider.' account is active';
        }

        DB::table('invoicer_accounts')->where('livemode', $live)->where('active', true)->update(['active' => false, 'updated_at' => $now]);
        DB::table('invoicer_accounts')->where('id', $target->id)->update(['active' => true, 'updated_at' => $now]);

        $audit->record(
            action: 'invoicer_account.activated',
            resourceType: 'invoicer_account',
            resourceId: (string) $target->id,
            actor: AuditActor::system(),
            changes: ['provider' => $driver, 'livemode' => $live, 'replaces' => $active?->id],
        );

        return ($created ? 'registered and ' : '').'activated';
    }
}
