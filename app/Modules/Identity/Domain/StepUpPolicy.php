<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * What evidence of a fresh second factor has to look like (ADR 0005, ventSSO
 * v1.6.1 `docs/integration/login-and-tokens.md` → Step-up). One rule, read by
 * both the place that marks a challenge satisfied and the place that spends
 * it, so the two cannot drift apart.
 */
final readonly class StepUpPolicy
{
    /** Clock skew allowed on `auth_time` (the OIDC leeway). */
    public const LEEWAY_SECONDS = 60;

    /**
     * @param  list<string>  $mfaAmr  RFC 8176 values, at least one of which must be present
     * @param  list<string>  $acceptedAcr  when non-empty, the token's `acr` must be one of these
     */
    public function __construct(
        public int $maxAgeSeconds,
        public array $mfaAmr,
        public array $acceptedAcr,
    ) {}

    /**
     * Null when the evidence holds up for `$subject` at `$now`; the audit cause when it does not.
     */
    public function fault(StepUpEvidence $evidence, string $subject, int $now): ?string
    {
        if ($evidence->subject !== $subject) {
            return 'subject_mismatch';
        }

        if ($evidence->authTime === null
            || $now - $evidence->authTime > $this->maxAgeSeconds
            || $evidence->authTime - $now > self::LEEWAY_SECONDS) {
            return 'auth_time_stale';
        }

        if ($this->mfaAmr === [] || array_intersect($evidence->amr, $this->mfaAmr) === []) {
            return 'amr_missing';
        }

        if ($this->acceptedAcr !== [] && ! in_array($evidence->acr, $this->acceptedAcr, true)) {
            return 'acr_mismatch';
        }

        return null;
    }
}
