<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpUnavailable;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\RoleLimit;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * The one door every human admin money action goes through (ADR 0005, D6,
 * D11, D14). `/v1` machine calls never come here — and a contract test holds
 * that.
 *
 * THE ORDER, and none of it is skippable:
 *  1. the role (`finance`) — the route already asked; asked again here;
 *  2. the REFERENCE AMOUNT: HUF as is, any other currency through the Fx
 *     module's MNB conversion (one rounding, the `fx_rate_id` recorded). No
 *     rate: fail-closed, `fx_rate_unavailable`;
 *  3. the LIMIT (not the owner): per transaction, then per day. The step-up
 *     NEVER overrides a limit;
 *  4. the STEP-UP, when the reference amount is strictly above the threshold
 *     — the owner included. FAIL-CLOSED: no evidence, unavailable verifier,
 *     or evidence that does not hold up when re-checked here → refused;
 *  5. the execution: the daily count is reserved (a locked row), the
 *     challenge is SPENT, then the action runs.
 *
 * The challenge is spent before the money moves, not after. Spending it last
 * leaves a window in which the money has gone and the same single-use
 * evidence is still good for another request; and a failure to spend it after
 * the fact can only be reported, not undone. Spent first, a failure to spend
 * refuses the operation (fail-closed), and the price is that a refusal that
 * comes after it needs a fresh step-up.
 *
 * Every refusal happens before the Idempotency-Key is used, so the same key
 * may be sent again once the cause is gone.
 */
final readonly class AuthorizeSensitiveOperation
{
    /** Clock skew allowed on `auth_time` (the OIDC leeway). */
    private const LEEWAY_SECONDS = 60;

    public function __construct(
        private Authorization $authorization,
        private RoleLimits $limits,
        private StepUpVerifier $stepUp,
        private Fx $fx,
        private Currencies $currencies,
        private TenantContext $tenants,
        private AuditLog $audit,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $perform  the Domain call; runs only when everything above held
     * @param  list<class-string<Throwable>>  $refusedBeforeMoney  what the Domain throws when it
     *                                                             refuses BEFORE any money could move — those release the day's reservation;
     *                                                             any other failure keeps it (the outcome may be unknown: conservative).
     *                                                             Empty by default, and a generic exception belongs in it only if the
     *                                                             caller knows nothing it can come from was done yet
     * @return array{result: T, referenceMinor: int, fxRateIds: list<string>}
     *
     * @throws SensitiveOperationRefused
     * @throws Throwable whatever `$perform` throws, rethrown unchanged (the Domain refusals the caller maps)
     */
    public function run(SensitiveOperation $operation, Closure $perform, array $refusedBeforeMoney = []): array
    {
        $this->authorization->require('finance', $operation->name);

        [$referenceMinor, $rateIds] = $this->reference($operation);

        $limit = $this->limits->effective($operation->identity->roles);

        if ($limit !== null) {
            $this->enforceLimit($operation, $limit, $referenceMinor, $rateIds);
        }

        $binding = null;

        if ($referenceMinor > (int) Config::get('ventpay.identity.step_up.threshold_minor')) {
            $binding = $this->bind($operation);
            $this->requireStepUp($operation, $binding, $referenceMinor, $rateIds);
        }

        $reserved = false;
        // Taken once: a release that read the clock again after midnight would
        // credit a day that was never charged.
        $day = $this->limits->day();

        if ($limit !== null) {
            $reserved = $this->limits->reserve($operation->identity->subject, $referenceMinor, $limit->dailyMinor, $day);

            if (! $reserved) {
                $this->deny($operation, 'daily_limit_exceeded', $referenceMinor, $rateIds, $limit->dailyMinor, 'The daily limit would be exceeded.');
            }
        }

        if ($binding !== null) {
            $this->spend($operation, $binding, $referenceMinor, $rateIds, $reserved, $day);
        }

        try {
            $result = $perform();
        } catch (Throwable $e) {
            if ($reserved && $this->refusedBeforeMoney($e, $refusedBeforeMoney)) {
                $this->limits->release($operation->identity->subject, $referenceMinor, $day);
            }

            throw $e;
        }

        return ['result' => $result, 'referenceMinor' => $referenceMinor, 'fxRateIds' => $rateIds];
    }

    /**
     * Claims the single-use evidence BEFORE the money moves. Anything that
     * goes wrong claiming it refuses the operation: the reservation goes back
     * (nothing has happened yet), and the reason is audited as a code — never
     * the verifier's message, which is ventSSO's text.
     *
     * @param  list<string>  $rateIds
     */
    private function spend(SensitiveOperation $operation, StepUpBinding $binding, int $referenceMinor, array $rateIds, bool $reserved, string $day): void
    {
        try {
            $this->stepUp->consume($binding);
        } catch (Throwable) {
            if ($reserved) {
                $this->limits->release($operation->identity->subject, $referenceMinor, $day);
            }

            $this->record($operation, 'step_up.rejected', ['reference_minor' => $referenceMinor, 'fx_rate_ids' => $rateIds, 'cause' => 'consume_failed']);

            throw new SensitiveOperationRefused('step_up_required', 'The second factor could not be used; a fresh one is required.');
        }

        $this->record($operation, 'step_up.consumed', ['reference_minor' => $referenceMinor]);
    }

    /**
     * @return array{0: int, 1: list<string>} HUF minor units (whole forints) and the quotations used
     */
    private function reference(SensitiveOperation $operation): array
    {
        $reference = $this->currencies->get(RoleLimit::CURRENCY);

        if ($operation->amount->currency->code === $reference->code) {
            return [$operation->amount->amountMinor, []];
        }

        try {
            $converted = $this->fx->convert($operation->amount, $reference, Date::now('Europe/Budapest')->toDateString());
        } catch (Throwable) {
            // Whatever the reason — too old, no feed, unknown currency — a rate
            // is never invented, and without one the limit cannot be applied.
            $this->deny($operation, 'fx_rate_unavailable', 0, [], 0, 'No current exchange rate to measure the amount against the limit.');
        }

        return [$converted->amount->amountMinor, $converted->rateIds()];
    }

    /**
     * @param  list<string>  $rateIds
     */
    private function enforceLimit(SensitiveOperation $operation, RoleLimit $limit, int $referenceMinor, array $rateIds): void
    {
        if ($referenceMinor > $limit->perTransactionMinor) {
            $this->deny($operation, 'limit_exceeded', $referenceMinor, $rateIds, $limit->perTransactionMinor, 'The amount is above your limit for one action.');
        }

        // The cheap look, so a daily-limit refusal comes BEFORE the step-up
        // question (ADR order); the locked reservation below is what decides.
        if ($this->limits->usedToday($operation->identity->subject) + $referenceMinor > $limit->dailyMinor) {
            $this->deny($operation, 'daily_limit_exceeded', $referenceMinor, $rateIds, $limit->dailyMinor, 'The daily limit would be exceeded.');
        }
    }

    private function bind(SensitiveOperation $operation): StepUpBinding
    {
        return new StepUpBinding(
            tenantId: $this->tenants->id(),
            mode: $this->tenants->mode()->value,
            subject: $operation->identity->subject,
            operation: $operation->name,
            idempotencyKey: $operation->idempotencyKey,
            bodyHash: $operation->bodyHash,
        );
    }

    /**
     * @param  list<string>  $rateIds
     */
    private function requireStepUp(SensitiveOperation $operation, StepUpBinding $binding, int $referenceMinor, array $rateIds): void
    {
        $context = ['reference_minor' => $referenceMinor, 'fx_rate_ids' => $rateIds];

        try {
            $evidence = $this->stepUp->evidenceFor($binding);
        } catch (StepUpUnavailable) {
            $this->record($operation, 'step_up.rejected', $context + ['cause' => 'unavailable']);

            throw new SensitiveOperationRefused('step_up_unavailable', 'A fresh second factor is required, and ventSSO cannot provide one yet.');
        }

        if ($evidence === null) {
            $this->record($operation, 'step_up.requested', $context);

            throw new SensitiveOperationRefused('step_up_required', 'A fresh second factor is required for this amount.');
        }

        $fault = $this->faultIn($evidence, $operation);

        if ($fault !== null) {
            $this->record($operation, 'step_up.rejected', $context + ['cause' => $fault]);

            throw new SensitiveOperationRefused('step_up_required', 'The second factor does not hold up; a fresh one is required.');
        }

        $this->record($operation, 'step_up.satisfied', $context);
    }

    /**
     * The verifier's answer, checked again here: a verifier that is wrong must
     * not open the door.
     */
    private function faultIn(StepUpEvidence $evidence, SensitiveOperation $operation): ?string
    {
        if ($evidence->subject !== $operation->identity->subject) {
            return 'subject_mismatch';
        }

        $now = Carbon::now()->getTimestamp();
        $maxAge = (int) Config::get('ventpay.identity.step_up.max_age_seconds', 300);

        if ($evidence->authTime === null || $now - $evidence->authTime > $maxAge || $evidence->authTime - $now > self::LEEWAY_SECONDS) {
            return 'auth_time_stale';
        }

        /** @var list<string> $accepted */
        $accepted = (array) Config::get('ventpay.identity.step_up.mfa_amr', []);

        if (array_intersect($evidence->amr, $accepted) === []) {
            return 'amr_missing';
        }

        $acr = Config::get('ventpay.identity.step_up.acr');

        if (is_string($acr) && $acr !== '' && $evidence->acr !== $acr) {
            return 'acr_mismatch';
        }

        return null;
    }

    /**
     * @param  list<string>  $rateIds
     *
     * @throws SensitiveOperationRefused
     */
    private function deny(SensitiveOperation $operation, string $code, int $referenceMinor, array $rateIds, int $limitMinor, string $message): never
    {
        $this->record($operation, 'limit.denied', [
            'cause' => $code,
            'reference_minor' => $referenceMinor,
            'limit_minor' => $limitMinor,
            'fx_rate_ids' => $rateIds,
        ]);

        throw new SensitiveOperationRefused($code, $message);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function record(SensitiveOperation $operation, string $action, array $changes): void
    {
        $this->audit->record(
            $action,
            $operation->resourceType,
            $operation->resourceId,
            AuditActor::member($operation->identity->subject),
            ['operation' => $operation->name] + $changes,
        );
    }

    /**
     * @param  list<class-string<Throwable>>  $safe
     */
    private function refusedBeforeMoney(Throwable $e, array $safe): bool
    {
        foreach ($safe as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
