<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountBrowse;
use App\Modules\Invoicing\Domain\InvoicerAccountView;
use Illuminate\Database\DatabaseManager;

final class DatabaseInvoicerAccountBrowse implements InvoicerAccountBrowse
{
    public function __construct(private readonly DatabaseManager $database) {}

    public function all(): array
    {
        return $this->database->connection()->table('invoicer_accounts')
            ->select(['id', 'provider', 'display_name', 'active'])
            ->orderByDesc('active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): InvoicerAccountView => new InvoicerAccountView(
                id: (string) $row->id,
                provider: (string) $row->provider,
                displayName: (string) $row->display_name,
                active: (bool) $row->active,
            ))
            ->values()
            ->all();
    }
}
