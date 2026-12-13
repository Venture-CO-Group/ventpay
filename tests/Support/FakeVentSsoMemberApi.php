<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ventSSO's service member API (v1.15) as a test stand-in: discovery, a
 * client_credentials token endpoint and the `/service/organizations/{org}/members`
 * routes, answering what the test set. Nothing leaves the process.
 */
final class FakeVentSsoMemberApi
{
    public const ISSUER = 'https://sso.example';

    public const ORGANIZATION = '7';

    public const API = self::ISSUER.'/api/admin/v1/service/organizations/'.self::ORGANIZATION.'/members';

    /** @var list<array{status: int, body: array<string, mixed>, headers: array<string, string>}> */
    private array $queue = [];

    /** @var list<int> the status the token endpoint answers, one per call (200 once the list runs out) */
    public array $tokenStatuses = [];

    public int $tokensIssued = 0;

    private bool $connectionFails = false;

    /** @var list<mixed> the `allow_redirects` option of every token and member-API call */
    public array $redirectOptions = [];

    /** The member API (not discovery, not the token endpoint) cannot be reached. */
    public function connectionFails(): void
    {
        $this->connectionFails = true;
    }

    public static function install(): self
    {
        Cache::flush();
        config()->set('ventpay.family.ventsso_issuer', self::ISSUER);
        config()->set('ventpay.identity.membership.organization_id', self::ORGANIZATION);
        config()->set('ventpay.identity.membership.client_id', 'members-client');
        config()->set('ventpay.identity.membership.client_secret', 'members-secret');

        $api = new self;
        Http::fake(['sso.example/*' => $api->router()]);

        return $api;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function answer(int $status, array $body = [], array $headers = []): self
    {
        $this->queue[] = ['status' => $status, 'body' => $body, 'headers' => $headers];

        return $this;
    }

    /** @return list<Request> the calls that reached the member API (not discovery, not the token endpoint) */
    public function apiCalls(): array
    {
        return array_values(array_filter(
            array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all()),
            fn (Request $r): bool => str_contains($r->url(), '/api/admin/v1/'),
        ));
    }

    /** @return list<Request> */
    public function tokenCalls(): array
    {
        return array_values(array_filter(
            array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all()),
            fn (Request $r): bool => str_ends_with($r->url(), '/oauth/token'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function member(string $id = '11', string $role = 'member', string $status = 'active', string $name = 'Anna'): array
    {
        return ['user_id' => $id, 'name' => $name, 'email' => "user{$id}@example.test", 'role' => $role, 'status' => $status];
    }

    private function router(): callable
    {
        return function (Request $request, array $options = []) {
            $url = $request->url();

            if (str_ends_with($url, '/oauth/token') || str_contains($url, '/api/admin/v1/')) {
                $this->redirectOptions[] = $options['allow_redirects'] ?? null;
            }

            if (str_ends_with($url, '/.well-known/openid-configuration')) {
                return Http::response([
                    'issuer' => self::ISSUER,
                    'token_endpoint' => self::ISSUER.'/oauth/token',
                    'authorization_endpoint' => self::ISSUER.'/oauth/authorize',
                    'jwks_uri' => self::ISSUER.'/.well-known/jwks.json',
                ]);
            }

            if (str_ends_with($url, '/oauth/token')) {
                $this->tokensIssued++;
                $status = array_shift($this->tokenStatuses) ?? 200;

                return $status === 200
                    ? Http::response(['access_token' => 'svc-token-'.$this->tokensIssued, 'token_type' => 'Bearer', 'expires_in' => 900])
                    : Http::response(['error' => 'invalid_client'], $status);
            }

            if ($this->connectionFails) {
                throw new ConnectionException('unreachable');
            }

            $next = array_shift($this->queue) ?? ['status' => 200, 'body' => ['data' => []], 'headers' => []];

            return Http::response($next['body'], $next['status'], $next['headers']);
        };
    }

    private function __construct() {}
}
