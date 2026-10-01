<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

/**
 * Where one attempt to wire a family application into a tenant stands
 * (ADR 0003 §2).
 *
 * `Draft` exists for one instant, inside `StartSetup`: a row is created here
 * and named in the same call, so nothing outside the aggregate ever observes
 * it — but it is the sequence's own first rung, and `assertCanMoveTo()`
 * measures from it like any other.
 *
 * `Abandoned` is the one state reachable from everywhere except the two
 * terminal ones — a setup gives up from wherever it stood, never from
 * `Completed` (nothing to give up on any more) and never a second time from
 * `Abandoned` itself.
 */
enum SetupState: string
{
    case Draft = 'draft';
    case Named = 'named';
    case Scoped = 'scoped';
    case ClientRegistered = 'client_registered';
    case EndpointRegistered = 'endpoint_registered';
    case KeyRevealed = 'key_revealed';
    case Tested = 'tested';
    case AwaitingVentsso = 'awaiting_ventsso';
    case Completed = 'completed';
    case Abandoned = 'abandoned';

    /**
     * The forward path, `Draft` first — the one sequence ADR 0003 §2 names.
     *
     * @return list<self>
     */
    private static function sequence(): array
    {
        return [
            self::Draft,
            self::Named,
            self::Scoped,
            self::ClientRegistered,
            self::EndpointRegistered,
            self::KeyRevealed,
            self::Tested,
            self::AwaitingVentsso,
            self::Completed,
        ];
    }

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Abandoned;
    }

    /**
     * @throws InvalidTransition when `$to` is not the one state immediately
     *                           after this one in the sequence, and is not
     *                           `Abandoned` reached from a non-terminal state
     */
    public function assertCanMoveTo(self $to): void
    {
        if ($to === self::Abandoned) {
            if ($this->isTerminal()) {
                throw InvalidTransition::between($this, $to);
            }

            return;
        }

        $sequence = self::sequence();
        $fromIndex = array_search($this, $sequence, true);
        $toIndex = array_search($to, $sequence, true);

        if ($fromIndex === false || $toIndex === false || $toIndex !== $fromIndex + 1) {
            throw InvalidTransition::between($this, $to);
        }
    }
}
