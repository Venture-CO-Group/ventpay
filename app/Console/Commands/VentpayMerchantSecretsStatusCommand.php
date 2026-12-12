<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\CountsMerchantSecretKeys;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * HUMAN-QUEUE #155 (a): which secrets key the merchant invoicer keys are
 * sealed under — counts per key id, never a key or a secret. Run in the ops
 * container; `set-secret.sh --clear VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS`
 * reads its last line and clears only when no row needs a previous key.
 *
 * The last line is machine-read: `current_rows=N previous_rows=N unknown_rows=N`.
 */
final class VentpayMerchantSecretsStatusCommand extends Command
{
    use CountsMerchantSecretKeys;

    protected $signature = 'ventpay:merchant-secrets-status';

    protected $description = 'Count the merchant invoicer keys per secrets key: current, previous, unknown.';

    public function handle(): int
    {
        try {
            $box = MerchantSecretBox::fromConfig();
        } catch (InvalidArgumentException) {
            $this->components->error('VENTPAY_MERCHANT_SECRETS_KEY (or a previous key) is malformed.');

            return self::FAILURE;
        }

        if ($box === null) {
            $this->components->error('VENTPAY_MERCHANT_SECRETS_KEY is empty.');

            return self::FAILURE;
        }

        $counts = $this->merchantSecretKeyCounts($box);

        foreach ($counts['by_key'] as $keyId => $entry) {
            $this->line("{$entry['class']} {$keyId} {$entry['rows']}");
        }

        $this->line("current_rows={$counts['current']} previous_rows={$counts['previous']} unknown_rows={$counts['unknown']}");

        return self::SUCCESS;
    }
}
