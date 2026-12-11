<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Customers\Domain\ExternalRef;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantAlreadyExists;
use App\Modules\Payments\Domain\Merchant\MerchantClosed;
use App\Modules\Payments\Domain\Merchant\MerchantContactChange;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\Merchant\MerchantPage;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Payments\Domain\Merchant\OnboardingKeyReused;
use App\Modules\Payments\Domain\Merchant\OnboardingSession;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Merchants (ADR 0012 1.) on the bound tenant and world.
 *
 * The order of `create()` matters: the provider account is asked for first,
 * with an idempotency key derived from the merchant's reference and world,
 * and only then are the rows written. A request that fails between the two
 * and is retried reaches the SAME provider account (spec 12.4), not a second
 * one.
 */
final class DatabaseMerchants implements Merchants
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly ServiceClients $serviceClients,
        private readonly GatewayProviders $providers,
        private readonly GatewayFactory $gateways,
        private readonly Repository $config,
    ) {}

    public function create(MerchantDraft $draft): Merchant
    {
        ExternalRef::assertValid($draft->externalRef);
        $this->assertPrefixAllowed($draft->externalRef);
        $this->assertConnectAllowed('creation');

        if ($this->table('merchants')->where('external_ref', $draft->externalRef)->exists()) {
            throw MerchantAlreadyExists::forReference();
        }

        [$provider, $gateway] = $this->gateway();
        $live = $this->tenants->mode()->isLive();

        $account = $gateway->createConnectedAccount(new ConnectedAccountRequest(
            merchantId: $draft->externalRef,
            country: $draft->country,
            currency: $draft->currency,
            legalForm: $draft->legalForm,
            legalName: $draft->legalName,
            displayName: $draft->displayName,
            email: $draft->email,
            phone: $draft->phone,
            url: $draft->url,
            businessCategory: $draft->businessCategory,
            taxNumber: $draft->taxNumber,
            euVatNumber: $draft->euVatNumber,
            registeredAddress: $draft->registeredAddress,
            representative: $draft->representative,
            idempotencyKey: 'merchant:'.$this->tenants->id().':'.($live ? 'live' : 'test').':'.hash('sha256', $draft->externalRef).':account',
        ));

        $id = (string) Str::uuid();
        $now = Carbon::now();

        try {
            $this->database->connection()->transaction(function () use ($id, $draft, $account, $provider, $now): void {
                $this->table('merchants')->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'external_ref' => $draft->externalRef,
                    // The trade name, never the legal name: a sole proprietor's
                    // legal name is a person's name, and it is not kept.
                    'display_name' => $draft->displayName,
                    'country' => $draft->country,
                    'currency' => $draft->currency,
                    'business_category' => $draft->businessCategory->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + $this->stateColumns($account));

                $this->table('merchant_gateway_accounts')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'merchant_id' => $id,
                    'provider' => $provider,
                    'account_reference' => $account->reference,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                // The reference and the category: no name, no e-mail, no tax
                // number — the audit trail is kept for years and has no
                // erasure path.
                $this->audit->record(
                    action: 'merchant.created',
                    resourceType: 'merchant',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: ['external_ref' => $draft->externalRef, 'country' => $draft->country, 'business_category' => $draft->businessCategory->value],
                );
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests for one reference raced past the check above.
            throw MerchantAlreadyExists::forReference();
        }

        return $this->find($id) ?? throw new InvalidArgumentException('The merchant just written cannot be read back.');
    }

    public function find(string $id): ?Merchant
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->visible($this->table('merchants'))->where('id', $id)->first();

        return $row === null ? null : $this->merchantFrom($row);
    }

    public function page(?string $externalRef = null, ?MerchantStatus $status = null, ?string $cursor = null, int $limit = 50): MerchantPage
    {
        $after = KeysetCursor::decode($cursor);

        if ($cursor !== null && $after === null) {
            throw new InvalidArgumentException('The cursor is not one this API issued.');
        }

        $query = $this->visible($this->table('merchants'))
            ->when($externalRef !== null, fn (Builder $q) => $q->where('external_ref', $externalRef))
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status?->value))
            ->when($after !== null, fn (Builder $q) => $q->whereRaw('(created_at, id) > (?, ?)', $after?->boundary() ?? []))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit + 1);

        $rows = $query->get()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new MerchantPage(
            merchants: array_map(fn (object $row): Merchant => $this->merchantFrom($row), $rows),
            nextCursor: $more && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function changeContact(string $id, MerchantContactChange $change, string $idempotencyKey): ?Merchant
    {
        $merchant = $this->find($id);

        if ($merchant === null) {
            return null;
        }

        if ($merchant->status->isFinal()) {
            throw MerchantClosed::of($merchant->status);
        }

        $this->assertConnectAllowed('update');
        [, $gateway] = $this->gateway();

        $account = $gateway->updateConnectedAccount(new ConnectedAccountUpdate(
            accountReference: $this->accountReference($id),
            displayName: $change->displayName,
            email: $change->email,
            phone: $change->phone,
            url: $change->url,
            clearUrl: $change->clearUrl,
            // The caller's key, bound to this merchant: a retry is one change
            // at the provider, and A→B→A within a day is three.
            idempotencyKey: 'merchant:'.$id.':contact:'.hash('sha256', $idempotencyKey),
        ));

        $this->database->connection()->transaction(function () use ($id, $change, $account): void {
            $this->table('merchants')->where('id', $id)->update(
                ($change->displayName === null ? [] : ['display_name' => $change->displayName])
                + $this->stateColumns($account)
                + ['updated_at' => Carbon::now()]
            );

            // Which fields changed, never their values (personal data).
            $this->audit->record(
                action: 'merchant.contact_changed',
                resourceType: 'merchant',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['fields' => array_keys(array_filter([
                    'display_name' => $change->displayName !== null,
                    'email' => $change->email !== null,
                    'phone' => $change->phone !== null,
                    'url' => $change->url !== null || $change->clearUrl,
                ]))],
            );
        });

        return $this->find($id);
    }

    public function openOnboardingSession(string $id, array $components, string $idempotencyKey): ?OnboardingSession
    {
        $merchant = $this->find($id);

        if ($merchant === null) {
            return null;
        }

        if ($merchant->status->isFinal()) {
            throw MerchantClosed::of($merchant->status);
        }

        $this->assertConnectAllowed('onboarding');

        $keyHash = hash('sha256', $idempotencyKey);
        $issued = $this->table('merchant_onboarding_sessions')
            ->where('merchant_id', $id)
            ->where('idempotency_key_hash', $keyHash)
            ->first();

        if ($issued !== null) {
            // The same request again: the same session, without its secret —
            // it was handed out once and is kept nowhere (the
            // `checkout-sessions.url` precedent). A new session needs a new key.
            /** @var list<string> $codes */
            $codes = json_decode((string) $issued->components, true, 2, JSON_THROW_ON_ERROR);

            if ($codes !== array_map(fn (OnboardingComponent $c): string => $c->value, $components)) {
                throw OnboardingKeyReused::make();
            }

            return new OnboardingSession(
                components: array_map(fn (string $c): OnboardingComponent => OnboardingComponent::from($c), $codes),
                clientBootstrap: null,
                expiresAt: Carbon::parse((string) $issued->expires_at),
            );
        }

        [, $gateway] = $this->gateway();

        $session = $gateway->createAccountSession(new AccountSessionRequest(
            accountReference: $this->accountReference($id),
            components: $components,
            // Bound to this merchant and this key: a retry after a failure
            // between the provider and the row below reaches the same session.
            idempotencyKey: 'merchant:'.$id.':session:'.$keyHash,
        ));

        $values = array_map(fn (OnboardingComponent $c): string => $c->value, $components);

        $this->database->connection()->transaction(function () use ($id, $keyHash, $values, $session): void {
            $now = Carbon::now();

            $this->table('merchant_onboarding_sessions')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'merchant_id' => $id,
                'idempotency_key_hash' => $keyHash,
                'components' => json_encode($values, JSON_THROW_ON_ERROR),
                'expires_at' => $session->expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // That a session was handed out, and for what — never the secret.
            $this->audit->record(
                action: 'merchant.onboarding_session_issued',
                resourceType: 'merchant',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['components' => $values],
            );
        });

        return new OnboardingSession(
            components: $components,
            clientBootstrap: ClientBootstrap::encode($session),
            expiresAt: $session->expiresAt,
        );
    }

    /**
     * The live world without CONNECT_LIVE refuses here — in the operation,
     * for every caller (API, job, admin), not in a controller (ADR 0012 10.).
     */
    private function assertConnectAllowed(string $operation): void
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of($operation);
        }
    }

    /**
     * The deployment's gateway: merchants are on the platform's provider,
     * whatever a tenant's own subscriptions run on.
     *
     * @return array{0: string, 1: ConnectGateway}
     */
    private function gateway(): array
    {
        $provider = $this->providers->configured();
        $gateway = $this->gateways->make($provider);
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return [$provider, $gateway];
    }

    private function accountReference(string $merchantId): string
    {
        return (string) $this->table('merchant_gateway_accounts')->where('merchant_id', $merchantId)->value('account_reference');
    }

    /**
     * @return array<string, mixed>
     */
    private function stateColumns(ConnectedAccountState $account): array
    {
        $codes = fn (array $list): array => array_map(fn (RequirementCode $c): string => $c->value, $list);

        return [
            'status' => MerchantStatus::of($account)->value,
            'charges_enabled' => $account->chargesEnabled,
            'payouts_enabled' => $account->payoutsEnabled,
            'requirements' => json_encode([
                'currently_due' => $codes($account->currentlyDue),
                'past_due' => $codes($account->pastDue),
                'eventually_due' => $codes($account->eventuallyDue),
                'pending_verification' => $codes($account->pendingVerification),
            ], JSON_THROW_ON_ERROR),
            'disabled_reason' => $account->disabledReason?->value,
            'current_deadline' => $account->currentDeadline,
        ];
    }

    private function merchantFrom(object $row): Merchant
    {
        /** @var array{currently_due?: list<string>, past_due?: list<string>, eventually_due?: list<string>, pending_verification?: list<string>} $requirements */
        $requirements = json_decode((string) $row->requirements, true, 4, JSON_THROW_ON_ERROR);
        $codes = fn (string $key): array => array_map(
            fn (string $code): RequirementCode => RequirementCode::tryFrom($code) ?? RequirementCode::Other,
            $requirements[$key] ?? [],
        );

        return new Merchant(
            id: (string) $row->id,
            externalRef: (string) $row->external_ref,
            displayName: (string) $row->display_name,
            status: MerchantStatus::from((string) $row->status),
            chargesEnabled: (bool) $row->charges_enabled,
            payoutsEnabled: (bool) $row->payouts_enabled,
            currentlyDue: $codes('currently_due'),
            pastDue: $codes('past_due'),
            eventuallyDue: $codes('eventually_due'),
            pendingVerification: $codes('pending_verification'),
            disabledReason: $row->disabled_reason === null ? null : DisabledReason::from((string) $row->disabled_reason),
            currentDeadline: $row->current_deadline === null ? null : Carbon::parse((string) $row->current_deadline),
            country: (string) $row->country,
            currency: (string) $row->currency,
            createdAt: Carbon::parse((string) $row->created_at),
            updatedAt: Carbon::parse((string) $row->updated_at),
        );
    }

    /**
     * Only the merchants the caller may see (ADR 0012 14. (b)), the customers'
     * rule: the whole tenant for the system and a person, the client's own
     * prefix for a service client, and nothing for a client without one.
     */
    private function visible(Builder $query): Builder
    {
        $scope = $this->callerScope();

        if ($scope === true) {
            return $query;
        }

        if ($scope === false) {
            return $query->whereRaw('false');
        }

        // `starts_with`, not `like`: no wildcard and no escape character to
        // get wrong between PHP versions (a `\` escape once 500'd in prod).
        return $query->whereRaw('starts_with(external_ref, ?)', [$scope.':']);
    }

    private function callerScope(): string|bool
    {
        $actor = $this->actors->actor();

        if ($actor->type === 'system' || $actor->type === 'member') {
            return true;
        }

        if ($actor->type !== 'service_client' || $actor->id === null) {
            return false;
        }

        return $this->serviceClients->find($actor->id)->customerRefPrefix ?? false;
    }

    /**
     * The write side of the same rule (`DatabaseCustomers::assertPrefixAllowed`).
     */
    private function assertPrefixAllowed(string $externalRef): void
    {
        $actor = $this->actors->actor();
        $given = substr($externalRef, 0, strpos($externalRef, ':') ?: 0);

        if ($actor->type === 'system') {
            return;
        }

        if ($actor->type === 'member') {
            if (! $this->serviceClients->prefixIsLive($given)) {
                throw ExternalRefPrefixMismatch::forMember();
            }

            return;
        }

        if ($actor->type === 'service_client' && $actor->id !== null) {
            $prefix = $this->serviceClients->find($actor->id)->customerRefPrefix;

            if ($prefix === null || $given !== $prefix) {
                throw ExternalRefPrefixMismatch::forClient($actor->id);
            }

            return;
        }

        throw ExternalRefPrefixMismatch::forClient((string) $actor->id);
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
