<?php

declare(strict_types=1);

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\Contracts\OidcSignIn;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\Contracts\SsoTokenVerifier;
use App\Modules\Identity\Domain\Contracts\StepUpCompletion;
use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\Contracts\WorkspaceMemberDirectory;
use App\Modules\Identity\Domain\Contracts\WorkspaceMembers;
use App\Modules\Identity\Domain\RoleMapper;
use App\Modules\Identity\Domain\StepUpPolicy;
use App\Modules\Identity\Infrastructure\Auth\GuestGuard;
use App\Modules\Identity\Infrastructure\DatabaseServiceClients;
use App\Modules\Identity\Infrastructure\DatabaseWorkspaceMembers;
use App\Modules\Identity\Infrastructure\Sso\AuditedMembershipAdmin;
use App\Modules\Identity\Infrastructure\Sso\DatabaseStepUpVerifier;
use App\Modules\Identity\Infrastructure\Sso\DevServiceTokenVerifier;
use App\Modules\Identity\Infrastructure\Sso\DevSsoTokenVerifier;
use App\Modules\Identity\Infrastructure\Sso\MembershipAdminFactory;
use App\Modules\Identity\Infrastructure\Sso\UnavailableStepUpVerifier;
use App\Modules\Identity\Infrastructure\Sso\VentSsoOidc;
use App\Modules\Identity\Infrastructure\Sso\VentSsoServiceTokenVerifier;
use App\Modules\Identity\Infrastructure\Tenancy\RequestTenantResolver;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Providers\ModuleServiceProvider;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;

/**
 * Identity module — ventSSO OIDC client, service tokens and role mapping.
 * Stores no password.
 */
final class IdentityServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            ServiceClients::class => DatabaseServiceClients::class,
            StepUpCompletion::class => DatabaseStepUpVerifier::class,
            WorkspaceMembers::class => DatabaseWorkspaceMembers::class,
            WorkspaceMemberDirectory::class => DatabaseWorkspaceMembers::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(RoleMapper::class, fn (): RoleMapper => new RoleMapper(
            clientKey: (string) $this->app['config']->get('ventpay.identity.client_role_key'),
            knownRoles: array_values((array) $this->app['config']->get('ventpay.identity.roles')),
            aliases: (array) $this->app['config']->get('ventpay.identity.role_aliases', []),
        ));

        $this->app->bind(OidcSignIn::class, VentSsoOidc::class);

        // The operator team (ventSSO service member API, HUMAN-QUEUE #126): the
        // ventSSO driver when wired, the null one otherwise — and either way
        // every write is audited, by the decorator, once ventSSO accepted it.
        $this->app->scoped(MembershipAdmin::class, fn (): MembershipAdmin => new AuditedMembershipAdmin(
            $this->app->make(MembershipAdminFactory::class)->make(),
            $this->app->make(AuditLog::class),
        ));

        // The step-up (ADR 0005, HUMAN-QUEUE #125; ventSSO v1.6.1, owner
        // decision D8 of 2026-10-28). Switched off, the verifier refuses
        // everything above the threshold — the switch can only close.
        $this->app->bind(StepUpPolicy::class, fn (): StepUpPolicy => new StepUpPolicy(
            maxAgeSeconds: (int) $this->app['config']->get('ventpay.identity.step_up.max_age_seconds', 300),
            mfaAmr: array_values(array_filter((array) $this->app['config']->get('ventpay.identity.step_up.mfa_amr', []), 'is_string')),
            // What was asked for is always accepted too: a server whose
            // VENTSSO_STEP_UP_ACR names another level must not refuse every step-up.
            acceptedAcr: array_values(array_unique(array_filter([
                ...(array) $this->app['config']->get('ventpay.identity.step_up.accepted_acr', []),
                $this->app['config']->get('ventpay.identity.step_up.acr_values'),
            ], fn (mixed $v): bool => is_string($v) && $v !== ''))),
        ));
        $this->app->scoped(StepUpVerifier::class, fn (): StepUpVerifier => $this->app['config']->get('ventpay.identity.step_up.enabled') === true
            ? $this->app->make(DatabaseStepUpVerifier::class)
            : $this->app->make(UnavailableStepUpVerifier::class));

        // Family applications' /v1 tokens (Vemoa M3.4, 2026-10-23): with an
        // issuer configured, ventSSO `client_credentials` tokens verified
        // against its JWK set; without one, only the development verifier,
        // which refuses outside local/testing with the dev switch on. Neither
        // branch accepts anything by default — fail closed.
        $this->app->bind(ServiceTokenVerifier::class, function (): ServiceTokenVerifier {
            $issuer = $this->app['config']->get('ventpay.family.ventsso_issuer');

            return is_string($issuer) && trim($issuer) !== ''
                ? $this->app->make(VentSsoServiceTokenVerifier::class)
                : $this->app->make(DevServiceTokenVerifier::class);
        });

        // With an issuer configured, ID tokens are verified against its JWK
        // set; without one, only the development verifier exists, and it
        // refuses outside local/testing with the dev switch on.
        $this->app->bind(SsoTokenVerifier::class, function (): SsoTokenVerifier {
            $issuer = $this->app['config']->get('ventpay.family.ventsso_issuer');

            return is_string($issuer) && trim($issuer) !== ''
                ? $this->app->make(VentSsoOidc::class)
                : $this->app->make(DevSsoTokenVerifier::class);
        });

        // Emptying config/auth.php is not enough: LoadConfiguration merges the
        // framework's own auth defaults back over it (guards, providers,
        // passwords), which re-introduces a session guard, an Eloquent user
        // provider and a password broker. Identity is ventSSO's, so they are
        // removed here — at runtime, where it actually holds.
        $this->app['config']->set('auth.defaults.guard', 'ventsso');
        $this->app['config']->set('auth.defaults.passwords', null);
        $this->app['config']->set('auth.guards', ['ventsso' => ['driver' => 'ventsso']]);
        $this->app['config']->set('auth.providers', []);
        $this->app['config']->set('auth.passwords', []);
    }

    public function boot(): void
    {
        parent::boot();

        // Platform asks the question through its own contract; Identity answers
        // it. This binding is the only place the two modules meet.
        $this->app->singleton(TenantResolver::class, RequestTenantResolver::class);

        Auth::extend('ventsso', fn (): Guard => new GuestGuard);
    }
}
