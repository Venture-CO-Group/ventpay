<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\StepUpCompletion;
use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpChallenge;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpPolicy;
use App\Modules\Identity\Domain\StepUpRejected;
use App\Modules\Identity\Domain\StepUpUnavailable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The ventSSO step-up, on ventPay's side (ADR 0005; ventSSO v1.6.1; owner
 * decision D8, 2026-10-28, HUMAN-QUEUE #125).
 *
 * The challenge rows live in `step_up_challenges`, inside the bound tenant
 * and world (row level security + the mode policy). The browser goes through
 * `/admin/step-up/{id}` to ventSSO with `prompt=login`, `max_age=0` and
 * `acr_values`; the verified ID token's evidence is written here by
 * `satisfy()`, under the same `StepUpPolicy` the operation re-checks.
 *
 * A challenge recognises its request by every binding field — the person,
 * the operation, the Idempotency-Key (as a digest) and the body hash — so a
 * second factor proved for one refund lets exactly that refund through, once.
 */
final readonly class DatabaseStepUpVerifier implements StepUpCompletion, StepUpVerifier
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private StepUpPolicy $policy,
    ) {}

    public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
    {
        $this->assertBound($binding);

        $row = $this->bound($binding)
            ->where('state', 'satisfied')
            ->where('expires_at', '>', Date::now())
            ->orderByDesc('satisfied_at')
            ->first(['sso_sub', 'auth_time', 'amr', 'acr']);

        if ($row === null) {
            return null;
        }

        /** @var list<string> $amr */
        $amr = array_values(array_filter((array) json_decode((string) $row->amr, true), 'is_string'));

        return new StepUpEvidence(
            subject: (string) $row->sso_sub,
            authTime: Carbon::parse((string) $row->auth_time)->getTimestamp(),
            amr: $amr,
            acr: $row->acr === null ? null : (string) $row->acr,
        );
    }

    public function challenge(StepUpBinding $binding): StepUpChallenge
    {
        $this->assertBound($binding);

        return $this->database->connection()->transaction(function () use ($binding): StepUpChallenge {
            $now = Date::now();

            // A live challenge whose time ran out is no longer live: it frees
            // the one slot a request has (the partial unique index).
            $this->bound($binding)
                ->whereIn('state', ['pending', 'satisfied'])
                ->where('expires_at', '<=', $now)
                ->update(['state' => 'expired', 'updated_at' => $now]);

            $expires = $now->copy()->addMinutes(max(1, (int) Config::get('ventpay.identity.step_up.challenge_minutes', 10)));

            // The same request asked twice — a double click, two tabs, a retry
            // before finishing at ventSSO — is the same challenge: the index
            // lets one insert through, and everybody reads that one.
            $this->table()->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => $binding->tenantId,
                'livemode' => $binding->mode === 'live',
                'sso_sub' => $binding->subject,
                'operation' => $binding->operation,
                'idempotency_key_hash' => hash('sha256', $binding->idempotencyKey),
                'body_hash' => $binding->bodyHash,
                'state' => 'pending',
                'expires_at' => $expires,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $live = $this->bound($binding)
                ->whereIn('state', ['pending', 'satisfied'])
                ->first(['id', 'expires_at']);

            if ($live === null) {
                throw new StepUpUnavailable('No step-up challenge could be opened for this request.');
            }

            return new StepUpChallenge((string) $live->id, Carbon::parse((string) $live->expires_at)->utc()->toIso8601ZuluString());
        });
    }

    public function consume(StepUpBinding $binding): void
    {
        $this->assertBound($binding);

        $now = Date::now();

        // One conditional UPDATE: of two requests racing for the same evidence,
        // exactly one finds it `satisfied`.
        $spent = $this->bound($binding)
            ->where('state', 'satisfied')
            ->where('expires_at', '>', $now)
            ->orderBy('satisfied_at')
            ->value('id');

        $claimed = $spent !== null && $this->table()
            ->where('id', (string) $spent)
            ->where('state', 'satisfied')
            ->update(['state' => 'consumed', 'consumed_at' => $now, 'updated_at' => $now]) === 1;

        if (! $claimed) {
            throw new StepUpUnavailable('The step-up evidence for this request could not be claimed.');
        }
    }

    public function isOpenFor(string $challengeId, string $subject): bool
    {
        return Str::isUuid($challengeId) && $this->table()
            ->where('id', $challengeId)
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->value === 'live')
            ->where('sso_sub', $subject)
            ->where('state', 'pending')
            ->where('expires_at', '>', Date::now())
            ->exists();
    }

    public function satisfy(string $challengeId, string $subject, StepUpEvidence $evidence): void
    {
        if (! Str::isUuid($challengeId)) {
            throw new StepUpRejected('not_open');
        }

        $fault = $this->policy->fault($evidence, $subject, Date::now()->getTimestamp());

        if ($fault !== null) {
            throw new StepUpRejected($fault);
        }

        $this->database->connection()->transaction(function () use ($challengeId, $subject, $evidence): void {
            $now = Date::now();

            $row = $this->table()
                ->where('id', $challengeId)
                ->where('tenant_id', $this->tenants->id())
                ->where('livemode', $this->tenants->mode()->value === 'live')
                ->where('sso_sub', $subject)
                ->where('state', 'pending')
                ->where('expires_at', '>', $now)
                ->lockForUpdate()
                ->first(['id', 'expires_at', 'created_at']);

            if ($row === null) {
                throw new StepUpRejected('not_open');
            }

            $authTime = Carbon::createFromTimestamp((int) $evidence->authTime);

            // A sign-in from before the challenge was opened is not an answer
            // to it, whatever `max_age` ventSSO was asked for (security review).
            if ($authTime->getTimestamp() < Carbon::parse((string) $row->created_at)->getTimestamp() - StepUpPolicy::LEEWAY_SECONDS) {
                throw new StepUpRejected('auth_time_stale');
            }
            // The evidence is good for `max_age` after the sign-in, and never
            // past the challenge's own end — whichever comes first.
            $ends = Carbon::parse((string) $row->expires_at)->min($authTime->copy()->addSeconds($this->policy->maxAgeSeconds));

            $this->table()->where('id', $challengeId)->update([
                'state' => 'satisfied',
                'auth_time' => $authTime,
                'amr' => json_encode($evidence->amr, JSON_THROW_ON_ERROR),
                'acr' => $evidence->acr,
                'satisfied_at' => $now,
                'expires_at' => $ends,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * The binding names a tenant and a world; the session's must be the same
     * (row level security would hide a mismatch as "nothing there" — this
     * says it instead).
     */
    private function assertBound(StepUpBinding $binding): void
    {
        if (! $this->tenants->has() || $this->tenants->id() !== $binding->tenantId || $this->tenants->mode()->value !== $binding->mode) {
            throw new StepUpUnavailable('The step-up binding names another tenant or world than the one bound.');
        }
    }

    private function bound(StepUpBinding $binding): Builder
    {
        return $this->table()
            ->where('tenant_id', $binding->tenantId)
            ->where('livemode', $binding->mode === 'live')
            ->where('sso_sub', $binding->subject)
            ->where('operation', $binding->operation)
            ->where('idempotency_key_hash', hash('sha256', $binding->idempotencyKey))
            ->where('body_hash', $binding->bodyHash);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('step_up_challenges');
    }
}
