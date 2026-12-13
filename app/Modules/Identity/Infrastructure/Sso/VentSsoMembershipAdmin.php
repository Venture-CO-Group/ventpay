<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberInvitation;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\MembershipRefusal;
use App\Modules\Identity\Domain\MembershipRefused;
use App\Modules\Identity\Domain\OrganizationMember;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * ventSSO's service member API (v1.15), from the calling app's side:
 * `/api/admin/v1/service/organizations/{org}/members…` with a `client_credentials`
 * token holding `members:read` / `members:write`.
 *
 * WHAT IS SENT. Every write carries `reason` (3-500 characters, built from a
 * closed code) and `on_behalf_of` — the signed-in administrator's ventSSO user
 * id, so ventSSO's audit names the person behind the key. A write whose actor
 * has no such id does not go out. The POSTs carry an `Idempotency-Key`.
 *
 * WHAT IS BELIEVED. Nothing is echoed: a change is answered with the member as
 * ventSSO read it back. A 404 is one answer for a missing organization, an
 * ungranted one and a missing user, and it is reported as exactly that.
 *
 * WHAT FAILS HOW. A refusal of the CHANGE (404, 409, 422, 429) is a
 * `MembershipRefused` with a code the screen translates. A refusal of ventPay's
 * OWN standing (401 after a fresh token, 403, 5xx, no network) is
 * `MembershipAdminUnavailable`: nobody asked wrongly, the door is shut.
 * Messages never carry a body, an address, a token or a secret.
 */
final class VentSsoMembershipAdmin implements MembershipAdmin
{
    private const READ = 'members:read';

    private const WRITE = 'members:write';

    private const PER_PAGE = 100;

    /** A team is a handful of people; a hundred pages means something is wrong, not that it is big. */
    private const MAX_PAGES = 50;

    public function __construct(
        private readonly Http $http,
        private readonly Config $config,
        private readonly VentSsoServiceTokens $tokens,
        private readonly TenantContext $tenants,
        private readonly Cache $cache,
    ) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function members(): array
    {
        $members = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = $this->send('GET', '', self::READ, query: ['page' => $page, 'per_page' => self::PER_PAGE]);

            foreach ((array) ($body['data'] ?? []) as $row) {
                $member = is_array($row) ? $this->member($row) : null;

                if ($member !== null) {
                    $members[] = $member;
                }
            }

            $last = $body['meta']['last_page'] ?? 1;

            if (! is_int($last) || $page >= $last) {
                break;
            }
        }

        return $members;
    }

    public function invite(#[\SensitiveParameter] string $email, MemberRole $role, MemberChange $change): MemberInvitation
    {
        $body = $this->send('POST', '', self::WRITE, $this->write($change, 'invite', ['email' => $email, 'role' => $role->value]), key: $change->idempotencyKey);
        $data = $body['data'] ?? null;

        if (! is_array($data) || ! is_scalar($data['id'] ?? null)) {
            throw MembershipAdminUnavailable::because('the invitation answer was not understood');
        }

        return new MemberInvitation(
            id: (string) $data['id'],
            role: is_string($data['role'] ?? null) ? $data['role'] : $role->value,
            status: is_string($data['status'] ?? null) ? $data['status'] : 'pending',
            emailMasked: is_string($data['email_masked'] ?? null) ? $data['email_masked'] : null,
            expiresAt: is_string($data['expires_at'] ?? null) ? $data['expires_at'] : null,
        );
    }

    public function changeRole(string $userId, MemberRole $role, MemberChange $change): OrganizationMember
    {
        return $this->changed($this->send('PATCH', '/'.$this->user($userId), self::WRITE, $this->write($change, 'change role', ['role' => $role->value])));
    }

    public function deactivate(string $userId, MemberChange $change): OrganizationMember
    {
        return $this->changed($this->send('POST', '/'.$this->user($userId).'/deactivate', self::WRITE, $this->write($change, 'deactivate'), key: $change->idempotencyKey));
    }

    public function reactivate(string $userId, MemberChange $change): OrganizationMember
    {
        return $this->changed($this->send('POST', '/'.$this->user($userId).'/reactivate', self::WRITE, $this->write($change, 'reactivate'), key: $change->idempotencyKey));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function write(MemberChange $change, string $action, array $fields = []): array
    {
        $actor = $change->onBehalfOf();

        if ($actor === null) {
            throw new MembershipRefused(MembershipRefusal::ActorUnknown);
        }

        return [...$fields, 'reason' => $change->reason->sentence($action), 'on_behalf_of' => $actor];
    }

    /** The user id goes into a URL path: digits only, or no call at all. */
    private function user(string $userId): string
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $userId) !== 1) {
            throw new MembershipRefused(MembershipRefusal::NotFound);
        }

        return $userId;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function changed(array $body): OrganizationMember
    {
        $member = is_array($body['data'] ?? null) ? $this->member($body['data']) : null;

        return $member ?? throw MembershipAdminUnavailable::because('the member answer was not understood');
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function member(array $row): ?OrganizationMember
    {
        if (! is_scalar($row['user_id'] ?? null) || ! is_string($row['role'] ?? null) || ! is_string($row['status'] ?? null)) {
            return null;
        }

        return new OrganizationMember(
            userId: (string) $row['user_id'],
            name: is_string($row['name'] ?? null) ? $row['name'] : null,
            email: is_string($row['email'] ?? null) ? $row['email'] : null,
            role: $row['role'],
            status: $row['status'],
        );
    }

    /**
     * One call, with at most one retry on a 401 (the cached token may be dead).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, string $scope, array $body = [], array $query = [], ?string $key = null): array
    {
        $url = $this->url().$path;
        $sent = $this->derivedKey($method, $path, $body, $key);

        try {
            for ($attempt = 1; ; $attempt++) {
                $response = $this->call($this->request($scope, $sent), $method, $url, $body, $query);

                if ($response->status() === 401 && $attempt === 1) {
                    $this->tokens->forget($scope);

                    continue;
                }

                return $this->answer($response);
            }
        } catch (MembershipRefused $e) {
            // ventSSO keeps its answer to a key for 24 hours — a 404, 409 or 422 too — so the same key would
            // replay this refusal to every retry, a `busy` included. The next try of the same request is a new key.
            // NOT on MembershipAdminUnavailable (timeout, 5xx, connection): ventSSO stores no 5xx, and after a lost
            // response the same key makes it replay the original success — ventPay then audits it exactly once.
            if ($key !== null && $key !== '') {
                $this->burn($key);
            }

            throw $e;
        }
    }

    /**
     * The key ventSSO sees. Never the one ventPay's form sent: that is the person's browser's, scoped to a tenant and
     * a request, and ventSSO would pin a refusal to it for a day. Derived from everything that defines the request —
     * tenant, actor, operation, canonical body, the form's key and how many tries have been refused — so a corrected
     * resubmission (another body) and a retry after a refusal are NEW requests to ventSSO, and a replay of a success
     * is the same one. 64 hex characters (ventSSO takes up to 255).
     *
     * @param  array<string, mixed>  $body
     */
    private function derivedKey(string $method, string $path, array $body, ?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        $tenant = $this->tenants->has() ? $this->tenants->id() : '';

        return hash('sha256', implode('|', [
            $tenant,
            (string) ($body['on_behalf_of'] ?? ''),
            $method.' '.$path,
            $this->canonical($body),
            $key,
            (string) $this->cache->get($this->attemptKey($key), 0),
        ]));
    }

    private function burn(string $key): void
    {
        $name = $this->attemptKey($key);

        $this->cache->add($name, 0, 86400);
        $this->cache->increment($name);
    }

    private function attemptKey(string $key): string
    {
        return 'ventpay:members:idem-attempt:'.sha1(($this->tenants->has() ? $this->tenants->id() : '').'|'.$key);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function canonical(array $value): string
    {
        $sort = function (array $a) use (&$sort): array {
            foreach ($a as $k => $v) {
                if (is_array($v)) {
                    $a[$k] = $sort($v);
                }
            }
            ksort($a);

            return $a;
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function request(string $scope, ?string $key): PendingRequest
    {
        $request = $this->http->acceptJson()
            ->asJson()
            ->timeout((int) $this->config->get('ventpay.identity.membership.http_timeout_seconds', 5))
            // The bearer token goes to ventSSO's address only; a redirect is a failure, not a detour.
            ->withoutRedirecting()
            ->withToken($this->tokens->bearer($scope));

        return $key === null || $key === '' ? $request : $request->withHeaders(['Idempotency-Key' => $key]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     */
    private function call(PendingRequest $request, string $method, string $url, array $body, array $query): Response
    {
        try {
            return match ($method) {
                'GET' => $request->get($url, $query),
                'PATCH' => $request->patch($url, $body),
                default => $request->post($url, $body),
            };
        } catch (ConnectionException) {
            throw MembershipAdminUnavailable::because('it could not be reached');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(Response $response): array
    {
        $status = $response->status();
        $error = $response->json('error');
        $error = is_string($error) ? $error : null;

        if ($status >= 200 && $status < 300) {
            $json = $response->json();

            /** @var array<string, mixed> */
            return is_array($json) ? $json : [];
        }

        match (true) {
            $status === 404 => throw new MembershipRefused(MembershipRefusal::NotFound),
            $status === 409 => throw new MembershipRefused(MembershipRefusal::tryFrom((string) $error) ?? MembershipRefusal::Conflict),
            $status === 422 => throw new MembershipRefused($this->invalid($response, $error)),
            $status === 429 => throw new MembershipRefused(MembershipRefusal::RateLimited, $this->retryAfter($response)),
            default => throw MembershipAdminUnavailable::because("it answered HTTP {$status}"),
        };
    }

    private function invalid(Response $response, ?string $error): MembershipRefusal
    {
        if ($error === MembershipRefusal::LastOwner->value) {
            return MembershipRefusal::LastOwner;
        }

        if ($error === 'idempotency_key_reused' || $error === 'invalid_idempotency_key') {
            return MembershipRefusal::IdempotencyKeyReused;
        }

        return is_array($response->json('errors.on_behalf_of')) ? MembershipRefusal::ActorNotAuthorised : MembershipRefusal::Invalid;
    }

    private function retryAfter(Response $response): ?int
    {
        $after = $response->header('Retry-After');

        return ctype_digit($after) ? (int) $after : null;
    }

    /**
     * `{api}/service/organizations/{org}/members`. The organization id comes
     * from configuration and is digits only — the factory binds this class
     * only when it is, and a stray value never builds a path.
     */
    private function url(): string
    {
        $organization = $this->config->get('ventpay.identity.membership.organization_id');

        if (! is_string($organization) || preg_match('/^[1-9][0-9]{0,17}$/', $organization) !== 1) {
            throw MembershipAdminUnavailable::because('the organization id is not a ventSSO organization id');
        }

        $api = $this->tokens->resource();

        if (! str_starts_with($api, 'https://') && ! app()->environment(['local', 'testing'])) {
            throw MembershipAdminUnavailable::because('the Admin API address must be https');
        }

        return "{$api}/service/organizations/{$organization}/members";
    }
}
