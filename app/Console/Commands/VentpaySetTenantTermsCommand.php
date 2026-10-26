<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Contracts\TenantTermsStore;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantTerms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * A tenant's own Terms of Service on the hosted checkout (owner decision D5,
 * 2026-10-26): the address, its version and, optionally, the acceptance
 * sentence (`:url` and `:version` are filled in; without one the default
 * Hungarian sentence is used). `--clear` hands the tenant back to the
 * deployment's `VENTPAY_TERMS_URL`. Audited.
 *
 * A new terms version is a new `--terms-version`, never an edit of the old
 * one: the mandate a customer accepted names the version they saw. The same
 * address must be in the provider account's public details (Stripe Dashboard
 * → Public details → Terms of service) — Stripe refuses to collect the
 * acceptance otherwise.
 */
final class VentpaySetTenantTermsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:set-tenant-terms
        {tenant : The tenant slug}
        {--url= : The published Terms of Service, https}
        {--terms-version= : The terms\' version, e.g. 2026-10-26}
        {--text= : The acceptance sentence; must contain :url (default: the Hungarian sentence)}
        {--clear : Remove the tenant\'s own terms (back to VENTPAY_TERMS_URL)}';

    /** @var string */
    protected $description = 'Set (or --clear) a tenant\'s own Terms of Service shown on the hosted checkout';

    public function handle(TenantDirectory $directory, TenantContext $tenants, TenantTermsStore $store, AuditLog $audit): int
    {
        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $terms = null;

        if (! $this->option('clear')) {
            $terms = $this->terms();

            if ($terms === null) {
                return self::FAILURE;
            }
        }

        $before = $tenants->runFor($tenant->id, function () use ($store, $terms): ?TenantTerms {
            $before = $store->current();
            $terms === null ? $store->clear() : $store->set($terms);

            return $before;
        }, Mode::Test);

        // `audit_logs` is shared by both worlds: one row is seen from either.
        $tenants->runFor($tenant->id, fn () => $audit->recordChange(
            action: 'tenant.terms_changed',
            resourceType: 'tenant_terms',
            resourceId: null,
            actor: AuditActor::system(),
            before: $before === null ? [] : ['url' => $before->url, 'version' => $before->version, 'acceptance_text' => $before->acceptanceText],
            after: $terms === null ? [] : ['url' => $terms->url, 'version' => $terms->version, 'acceptance_text' => $terms->acceptanceText],
        ), Mode::Test);

        $this->components->info($terms === null
            ? "Tenant {$slug}: own terms removed; VENTPAY_TERMS_URL applies."
            : "Tenant {$slug}: terms {$terms->version} at {$terms->url}.");

        return self::SUCCESS;
    }

    private function terms(): ?TenantTerms
    {
        $url = (string) $this->option('url');
        $version = (string) $this->option('terms-version');
        $text = $this->option('text');

        // No brackets, parentheses, angle brackets or whitespace: the address
        // goes inside a markdown link on the provider's page, and one of those
        // would end the link early and start another.
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with($url, 'https://') || strlen($url) > 500
            || preg_match('/[\[\]()<>\s]/', $url) === 1) {
            $this->components->error('--url must be an https address of at most 500 characters, without ()[]<> or spaces.');

            return null;
        }

        if (preg_match('/^[0-9A-Za-z._-]{1,32}$/', $version) !== 1) {
            $this->components->error('--terms-version is required: letters, digits, dot, dash, underscore, at most 32.');

            return null;
        }

        if ($text !== null && (! str_contains($text, ':url') || mb_strlen($text) > 1000)) {
            $this->components->error('--text must name the terms (:url) and be at most 1000 characters.');

            return null;
        }

        // The provider shows at most 1200 characters there; a longer sentence
        // would make every checkout of this tenant fail.
        $template = $text ?? (string) Config::get('ventpay.payments.terms.tenant_acceptance_text');

        if (mb_strlen(str_replace([':url', ':version'], [$url, $version], $template)) > 1200) {
            $this->components->error('The acceptance sentence with the address filled in is longer than 1200 characters.');

            return null;
        }

        return new TenantTerms($url, $version, $text);
    }
}
