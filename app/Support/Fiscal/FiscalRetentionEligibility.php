<?php

declare(strict_types=1);

namespace App\Support\Fiscal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The rows `ventpay:prune-fiscal` would actually remove the PDF of: issued
 * before the line, not already marked `[retention]`, and — the part that is
 * easy to get wrong writing it twice — NOT a document a NEWER, still-in-
 * retention correction refers to (a 2017 invoice corrected in 2020 is read
 * together with that correction until the correction's own horizon).
 *
 * `ventpay:prune-fiscal` and `ventpay:archive-pending-to-vault` share this
 * ONE predicate rather than each keeping its own copy of the `whereNotExists`
 * exception, which is exactly what went missing the first time: the transfer
 * command moved a pre-line invoice into the vault while a later, in-retention
 * correction still needed to be read alongside it, and prune could no longer
 * find (or discard) that PDF once it lived under a non-`ventvault-pending/`
 * reference the transfer itself had just written.
 *
 * `ventpay:archive-pending-to-vault` uses this NEGATED — a row prune would
 * remove must never be freshly copied into the vault, so the transfer command
 * skips exactly the rows this class marks prunable.
 */
final class FiscalRetentionEligibility
{
    public const RETENTION_MARKER = '[retention]';

    /**
     * Applies the predicate directly onto $query, which must already be
     * scoped to `fiscal_documents` (optionally aliased as $table) for ONE
     * tenant.
     *
     * @param  Builder  $query  a query builder already filtered to one
     *                          tenant's `fiscal_documents` rows
     * @param  string  $table  the table name AS IT APPEARS IN THIS QUERY —
     *                         the bare table name normally, or an alias when
     *                         the caller aliased it (a self-referencing
     *                         `whereNotExists` subquery testing one specific
     *                         row, which is how the transfer command gets the
     *                         predicate's NEGATION without duplicating it)
     */
    public static function applyPrunable(Builder $query, string $table, string $tenantId, Carbon $line): Builder
    {
        return $query
            ->where("{$table}.issued_at", '<', $line)
            ->where(fn ($q) => $q->whereNull("{$table}.pdf_reference")->orWhere("{$table}.pdf_reference", '!=', self::RETENTION_MARKER))
            ->whereNotExists(fn ($newer) => $newer
                ->from('fiscal_documents as newer')
                ->where('newer.tenant_id', $tenantId)
                ->whereColumn('newer.billing_document_id', "{$table}.billing_document_id")
                ->where('newer.issued_at', '>=', $line));
    }
}
