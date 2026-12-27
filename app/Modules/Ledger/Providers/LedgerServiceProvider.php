<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Providers;

use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\Contracts\CurrencyPositions;
use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\Contracts\SourcedEntries;
use App\Modules\Ledger\Infrastructure\DatabaseLedgerBalances;
use App\Modules\Ledger\Infrastructure\DatabaseLedgerBrowse;
use App\Modules\Ledger\Infrastructure\DatabaseReconciliation;
use App\Modules\Ledger\Infrastructure\DatabaseSourcedEntries;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Ledger\Infrastructure\ProviderLedger;
use App\Modules\Ledger\Infrastructure\Query\DatabaseCurrencyPositions;
use App\Modules\Ledger\Infrastructure\Query\DatabaseDocumentPostings;
use App\Modules\Ledger\Infrastructure\Query\DatabaseJournal;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

/**
 * Ledger module — Chart of accounts, double entry journal, balances and reconciliation.
 */
final class LedgerServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Scoped, so one command shares one fetch of the provider's ledger and
        // a queue worker starts clean between jobs. Left to the container's
        // default the memo would live exactly as long as whatever object
        // happened to hold it, which is not a lifetime anybody chose.
        $this->app->scoped(ProviderLedger::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->bookDomainEvents();
    }

    /**
     * Specifikáció 14.3: the outbox relay is what drives the ledger.
     *
     * A listener rather than a call from each module: the alternative is every
     * module knowing the ledger exists, and then the answer to "why is revenue
     * this number" has as many places to look as there are modules.
     *
     * Deliberately not queued. The relay already retries a listener that
     * throws, and it does so with the row unpublished — so a failure here is
     * retried with the event intact, which is exactly what is wanted. Sent to
     * a queue instead, the relay would mark the event delivered and the
     * failure would live in a failed job nobody reconciles against the ledger.
     */
    private function bookDomainEvents(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            $this->app->make(PostLedgerEntries::class)->handle($event);
        });
    }

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            Journal::class => DatabaseJournal::class,
            DocumentPostings::class => DatabaseDocumentPostings::class,
            CurrencyPositions::class => DatabaseCurrencyPositions::class,
            ReconciliationReadout::class => DatabaseReconciliation::class,
            LedgerBrowse::class => DatabaseLedgerBrowse::class,
            Ledger::class => LedgerPoster::class,
            LedgerBalances::class => DatabaseLedgerBalances::class,
            Reconciliation::class => DatabaseReconciliation::class,
            SourcedEntries::class => DatabaseSourcedEntries::class,
        ];
    }
}
