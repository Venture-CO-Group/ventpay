<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Console\Command;

/**
 * Issue a credit note against a finalised billing document (HUMAN-QUEUE #55).
 *
 * WHY THIS EXISTS AT ALL, and it is the second reviewer's finding: without a
 * caller, `credit()` is reachable only from its own test. Taking the mapping
 * off the deferred-producer list would then have been the same defect the list
 * exists to catch, one layer up — the test stops complaining while revenue
 * still goes in and never comes out. A capability with no way to invoke it is
 * not built.
 *
 * A command rather than a screen because the admin interface is blocked on
 * packages that do not exist yet (HUMAN-QUEUE #56). The screen, when it
 * arrives, calls the same contract.
 *
 * THE AMOUNT IS IN MINOR UNITS, and the command says so loudly. Forints have
 * no decimal part and euros have two; a command that accepted "127.00" would
 * have to parse it, and every parse of a money string is a place a float can
 * get in.
 *
 * THE REASON IS PRINTED, not filed. It becomes the line description on the
 * fiscal credit note — a numbered document the customer receives and the tax
 * authority is told about. The adapter collapses it to one line and bounds its
 * length so a paragraph cannot get the document rejected, but what survives is
 * read by the customer. A ticket number is fine; a colleague's opinion is not.
 *
 * WHAT THIS DOES NOT DO: it issues no fiscal document itself. A credit note that
 * reduces output tax needs one, and the Számlázz.hu adapter cannot correct an
 * invoice yet (HUMAN-QUEUE #51). Until it can, the entry this produces is a
 * VAT return item with no supporting document — which is why the ledger switch
 * is off and why the gate says so.
 */
final class VentpayCreditDocumentCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:credit-document
        {tenant : The tenant id}
        {document : The billing document to credit}
        {amount : The gross amount in MINOR UNITS — 12700 is 12 700 HUF, or 127.00 EUR}
        {--reason= : Why — PRINTED on the fiscal credit note the customer receives}
        {--key= : Idempotency key, derived from the operation this credit belongs to}
        {--mode= : test or live (required once live payments are on)}';

    protected $description = 'Issue a credit note against a finalised billing document.';

    public function handle(TenantContext $context, BillingDocuments $documents, Currencies $currencies): int
    {
        $mode = $this->chosenMode();

        $reason = trim((string) $this->option('reason'));
        $key = trim((string) $this->option('key'));

        if ($reason === '') {
            $this->error('--reason is required: a credit note without one cannot be explained later.');

            return self::FAILURE;
        }

        if ($key === '') {
            // The third prohibition, refused before anything is read. A
            // command run twice by an operator who did not see the first one
            // finish is exactly the case this stops.
            $this->error('--key is required: it is what makes a second run a retry rather than a second credit note.');

            return self::FAILURE;
        }

        $amount = (string) $this->argument('amount');

        if (preg_match('/^\d+$/', $amount) !== 1) {
            // Refused rather than cast. `(int) "127.00"` is 127, which in
            // forints is a hundredth of what the operator meant.
            // Positive, whole, and refused rather than cast. `(int) "127.00"`
            // is 127, which in forints is a hundredth of what was meant; and a
            // negative credit note is an invoice wearing the wrong name.
            $this->error('The amount has to be a positive whole number of minor units.');

            return self::FAILURE;
        }

        $documentId = (string) $this->argument('document');

        $outstanding = $context->runFor((string) $this->argument('tenant'), function () use (
            $documents, $currencies, $documentId, $amount, $reason, $key
        ): string {
            // The currency comes from the document, never from the command
            // line: a credit note is in the currency of the thing it corrects,
            // and a mistyped code would be a silently wrong amount.
            $currency = $currencies->get($documents->find($documentId)->total->currency->code);

            return $documents->credit($documentId, Money::of((int) $amount, $currency), $reason, $key)
                ->outstanding()
                ->formatted();
        }, $mode);

        $this->line("Billing document {$documentId} is credited.");
        $this->line('Still outstanding: '.$outstanding);
        // Not "only while LEDGER_AUTHORITATIVE is on", which this used to say:
        // the ledger posts regardless, and the switch only decides whether its
        // figures are the book of record or marked provisional.
        $this->line('The entry reaches the ledger through the outbox; until LEDGER_AUTHORITATIVE is on, its figures are marked provisional.');
        $this->warn('No fiscal credit note was issued — the invoicer cannot correct yet (HUMAN-QUEUE #51).');

        return self::SUCCESS;
    }
}
