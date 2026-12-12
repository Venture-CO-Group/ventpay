<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A tenant's allowed return origins (`tenant_return_urls`, Connect V5a; ADR
 * 0012 4. and 7.), the way the tenant's own terms are set: by the operator,
 * audited. One list per world — `--live` for the live one. An empty list
 * allows no return address at all: a merchant payment and a hosted onboarding
 * of this tenant are refused (422) until its origins are here.
 *
 * An entry is an origin: `https://book.vemoa.app`, or a native app's own
 * scheme for the onboarding deep link, `com.vemoa.business://onboarding`. No
 * path, no wildcard, no plain http. One bad entry refuses the whole command.
 */
final class VentpaySetTenantReturnUrlsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:set-tenant-return-urls
        {tenant : The tenant slug}
        {--add=* : An origin to allow, e.g. https://book.vemoa.app (repeatable)}
        {--remove=* : An origin to take off the list (repeatable)}
        {--live : The live world\'s list (default: the test world\'s)}
        {--list : Print the world\'s list}';

    /** @var string */
    protected $description = 'Allow (or remove) the origins a tenant\'s hosted pages may return to';

    public function handle(TenantDirectory $directory, TenantContext $tenants, TenantReturnOrigins $store, AuditLog $audit): int
    {
        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $mode = $this->option('live') ? Mode::Live : Mode::Test;
        $add = $this->origins((array) $this->option('add'));
        $remove = $this->origins((array) $this->option('remove'));

        if ($add === null || $remove === null) {
            return self::FAILURE;
        }

        if ($add === [] && $remove === []) {
            if ($this->option('list')) {
                $this->printList($tenants->runFor($tenant->id, fn (): array => $store->all(), $mode), $slug, $mode);

                return self::SUCCESS;
            }

            $this->components->error('Nothing to do: give --add, --remove or --list.');

            return self::FAILURE;
        }

        // The list and its audit row in one transaction: both or neither.
        $result = DB::transaction(function () use ($tenants, $tenant, $store, $audit, $add, $remove, $mode): ?array {
            $result = $tenants->runFor($tenant->id, function () use ($store, $add, $remove): ?array {
                $before = array_map(fn (ReturnOrigin $o): string => $o->value(), $store->all());
                $after = array_values(array_diff(array_unique([...$before, ...array_map(fn (ReturnOrigin $o): string => $o->value(), $add)]),
                    array_map(fn (ReturnOrigin $o): string => $o->value(), $remove)));

                if (count($after) > TenantReturnOrigins::LIMIT) {
                    return null;
                }

                $store->remove($remove);
                $store->add(array_values(array_filter($add, fn (ReturnOrigin $o): bool => in_array($o->value(), $after, true))));

                sort($after);

                return [$before, $after];
            }, $mode);

            if ($result === null) {
                return null;
            }

            [$before, $after] = $result;

            // `audit_logs` is shared by both worlds; the world is in the key.
            $tenants->runFor($tenant->id, fn () => $audit->recordChange(
                action: 'tenant.return_urls_changed',
                resourceType: 'tenant_return_urls',
                resourceId: null,
                actor: AuditActor::system(),
                before: ["{$mode->value}_origins" => $before],
                after: ["{$mode->value}_origins" => $after],
            ), Mode::Test);

            return $result;
        });

        if ($result === null) {
            $this->components->error('At most '.TenantReturnOrigins::LIMIT.' origins in one world.');

            return self::FAILURE;
        }

        $this->printList($tenants->runFor($tenant->id, fn (): array => $store->all(), $mode), $slug, $mode);

        return self::SUCCESS;
    }

    /**
     * @param  array<mixed>  $entries
     * @return list<ReturnOrigin>|null
     */
    private function origins(array $entries): ?array
    {
        $origins = [];

        foreach ($entries as $entry) {
            $origin = ReturnOrigin::parse((string) $entry);

            if ($origin === null) {
                $this->components->error('Not an allowed origin: '.mb_substr((string) $entry, 0, 100).'. Give scheme://host[:port] — https, or an app\'s own scheme; no path, no wildcard.');

                return null;
            }

            $origins[] = $origin;
        }

        return $origins;
    }

    /** @param  list<ReturnOrigin>  $origins */
    private function printList(array $origins, string $slug, Mode $mode): void
    {
        if ($origins === []) {
            $this->components->warn("Tenant {$slug} ({$mode->value}): no return origin — every return address is refused.");

            return;
        }

        $this->components->info("Tenant {$slug} ({$mode->value}): ".count($origins).' return origin(s).');

        foreach ($origins as $origin) {
            $this->line('  '.$origin->value());
        }
    }
}
