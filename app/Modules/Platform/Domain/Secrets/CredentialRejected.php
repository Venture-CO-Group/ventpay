<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use RuntimeException;

/**
 * A connector secret that was refused at the door (ADR 0014 7.): a code, and
 * nothing of the value — the message is the code, the exception carries no
 * input, so no log or trace can leak what was typed.
 */
final class CredentialRejected extends RuntimeException
{
    public const LIVE_KEY_IN_TEST_MODE = 'live_key_in_test_mode';

    public const WRONG_WORLD_KEY = 'wrong_world_key';

    public const INVALID_KEY = 'invalid_key';

    public const LIVE_WORLD_DISABLED = 'live_world_disabled';

    public const ACCOUNT_MISMATCH = 'account_mismatch';

    public const PROVIDER_UNVERIFIABLE = 'provider_unverifiable';

    public const PROVIDER_UNSUPPORTED = 'provider_unsupported';

    public const SEALER_UNAVAILABLE = 'sealer_unavailable';

    public const REASONS = [
        self::LIVE_KEY_IN_TEST_MODE, self::WRONG_WORLD_KEY, self::INVALID_KEY, self::LIVE_WORLD_DISABLED,
        self::ACCOUNT_MISMATCH, self::PROVIDER_UNVERIFIABLE, self::PROVIDER_UNSUPPORTED, self::SEALER_UNAVAILABLE,
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
