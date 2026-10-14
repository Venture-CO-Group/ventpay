<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * A credit note on a paid token order, for what is still unspent (M6.4b PR 6).
 *
 * No amount to type: the unspent tokens are taken back from the wallet and
 * the credit note's net is exactly what they were worth. What was spent was
 * supplied, and its revenue and VAT stay. The refund itself — the money going
 * back — is a separate step (`payment.refunded`), as for any credit note.
 */
final class VentpayCreditTokenOrderCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:credit-token-order
        {tenant : The tenant id}
        {order : The token order (its billing document id)}
        {--reason= : Why — PRINTED on the fiscal credit note the customer receives}
        {--key= : Idempotency key, derived from the operation this credit belongs to}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Credit the unspent part of a paid token order, taking the unspent tokens back.';

    public function handle(TenantContext $context, TokenPackageOrders $orders): int
    {
        $mode = $this->chosenMode();

        $reason = trim((string) $this->option('reason'));
        $key = trim((string) $this->option('key'));

        if ($reason === '' || $key === '') {
            $this->error('--reason and --key are required: a credit note needs an explanation and must be repeatable.');

            return self::FAILURE;
        }

        if (mb_strlen($key) > 150) {
            // The credit note stores it (190 at most) and the order's own
            // operations are keyed from it; a key this long is a mistake.
            $this->error('--key is at most 150 characters.');

            return self::FAILURE;
        }

        $order = (string) $this->argument('order');

        try {
            $credit = $context->runFor((string) $this->argument('tenant'), fn () => $orders->creditUnspent($order, $reason, $key), $mode);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Token order {$order}: {$credit->tokens} unspent token(s) taken back.");
        $this->line('Credit note: net '.$credit->net->formatted().', VAT '.$credit->tax->formatted().', gross '.$credit->gross->formatted().'.');
        $this->line('The gross is owed back to the customer; refund it through the payment.');

        return self::SUCCESS;
    }
}
