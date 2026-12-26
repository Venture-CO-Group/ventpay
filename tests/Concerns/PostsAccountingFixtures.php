<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loads a `tests/Golden/accounting/*.json` scenario into the ledger the way
 * the ledger golden test does: the events go through `PostLedgerEntries`,
 * with the quotations the fixture names. The expectations in those files are
 * written by hand and are never adjusted to the code (14th prohibition).
 */
trait PostsAccountingFixtures
{
    /**
     * @return array<string, mixed>
     */
    protected function accountingFixture(string $file): array
    {
        /** @var array<string, mixed> $scenario */
        $scenario = json_decode((string) file_get_contents(base_path('tests/Golden/accounting/'.$file)), true, flags: JSON_THROW_ON_ERROR);

        return $scenario;
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    protected function postAccountingFixture(array $scenario, string $tenantId): void
    {
        config()->set('ventpay.fx.provider', 'mnb');
        config()->set('ventpay.live.fx', true);

        /** @var list<array{currency: string, rate: string, quote_date: string, unit?: int}> $rates */
        $rates = $scenario['fx'] ?? [];

        foreach ($rates as $rate) {
            DB::table('fx_rates')->insert([
                'id' => (string) Str::uuid(),
                'currency' => $rate['currency'],
                'unit' => $rate['unit'] ?? 1,
                'rate' => $rate['rate'],
                'quote_date' => $rate['quote_date'],
                'source' => Config::get('ventpay.fx.provider'),
                'fetched_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /** @var array<string, string> $documents */
        $documents = $scenario['documents'];
        $posting = app(PostLedgerEntries::class);

        /** @var list<array{name: string, document?: string, payload: array<string, mixed>}> $events */
        $events = $scenario['events'];

        foreach ($events as $event) {
            $payload = $event['payload'];
            $documentId = isset($event['document']) ? $documents[$event['document']] : null;

            if ($documentId !== null) {
                $payload['billing_document_id'] = $documentId;
            }

            $posting->handle(new OutboxEvent(
                name: $event['name'],
                payload: $payload,
                id: $event['name'] === 'billing_document.finalized' && $documentId !== null
                    ? FinalizedEvent::idFor($documentId)
                    : (string) Str::uuid(),
                tenantId: $tenantId,
            ));
        }
    }
}
