<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A setup's signing key was already read once (ADR 0003 §2 step 6): "once"
 * is the whole point — a secret handed out a second time through the same
 * convenience door is a secret with two moments it could have leaked at
 * instead of one.
 *
 * `DatabaseIntegrationSetups::revealKey()` is the only place that can hit
 * this: it checks `signing_key_revealed_at` before calling
 * `WebhookEndpoints::revealFirstSigningKey()`, so a replay never reaches a
 * second live read of the key.
 */
final class AlreadyRevealed extends RuntimeException implements Conflict
{
    public static function forSetup(string $setupId): self
    {
        return new self("Integration setup {$setupId}'s signing key has already been revealed.");
    }

    public function problemType(): string
    {
        return 'integration-setup-key-already-revealed';
    }
}
