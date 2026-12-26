<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Creates the RESTRICTED Meilisearch key the application runs on (M7.1, ADR 0013).
 *
 * The master key can do everything — read every tenant's index, create keys,
 * delete indexes — so it lives in the `meilisearch` container and in the ops
 * container alone (`meili.env`), never in an app container. The application
 * gets this key instead: only indexes named `<prefix>-customers-*`, and only
 * `search`, `documents.add`, `documents.get`, `documents.delete`,
 * `indexes.create`, `settings.update` and `tasks.get` (the reindex waits for its own
 * write task before it sweeps). It cannot create a key, delete an
 * index, read another application's index or touch the instance's settings.
 *
 * A one-time ops step, run in the ops container where the master key is:
 *
 *   ./deploy.sh-style ops run:  ventpay:create-search-key | ./set-secret.sh MEILISEARCH_KEY
 *
 * The ONLY thing written to stdout is the key, so the pipe carries it and it
 * never touches argv, a file or the log; every message goes to stderr.
 */
final class VentpayCreateSearchKeyCommand extends Command
{
    private const NAME = 'ventpay-app';

    /** @var string */
    protected $signature = 'ventpay:create-search-key
        {--replace : Delete the existing ventpay-app key after creating the new one (rotation)}';

    /** @var string */
    protected $description = 'Create the restricted Meilisearch key the application uses; prints only the key';

    public function handle(): int
    {
        $host = rtrim((string) Config::get('ventpay.search.meilisearch.host', ''), '/');
        $master = (string) Config::get('ventpay.search.meilisearch.master_key', '');

        if ($host === '' || $master === '') {
            $this->error('MEILISEARCH_HOST and MEILISEARCH_MASTER_KEY are needed (the master key is in meili.env, ops container only).');

            return self::FAILURE;
        }

        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) Config::get('ventpay.search.meilisearch.index_prefix', 'ventpay')) ?: 'ventpay';
        $client = Http::baseUrl($host)->withToken($master)->acceptJson()->timeout(10);

        try {
            $existing = array_values(array_filter(
                (array) $client->get('/keys', ['limit' => 100])->throw()->json('results', []),
                fn (mixed $key): bool => is_array($key) && ($key['name'] ?? null) === self::NAME,
            ));

            if ($existing !== [] && ! $this->option('replace')) {
                $this->error('A ventpay-app key exists already. Use --replace to rotate it (the old key stops working).');

                return self::FAILURE;
            }

            $created = $client->post('/keys', [
                'name' => self::NAME,
                'description' => 'ventPay application: customer search indexes only',
                'actions' => ['search', 'documents.add', 'documents.get', 'documents.delete', 'indexes.create', 'settings.update', 'tasks.get'],
                'indexes' => ["{$prefix}-customers-*"],
                'expiresAt' => null,
            ])->throw();

            $key = (string) $created->json('key', '');

            if ($key === '') {
                $this->error('Meilisearch created no key.');

                return self::FAILURE;
            }

            foreach ($existing as $old) {
                $client->delete('/keys/'.rawurlencode((string) ($old['uid'] ?? '')))->throw();
            }
        } catch (Throwable $e) {
            // The class only: never a message that could carry the key.
            $this->error('The key could not be created ('.$e::class.').');

            return self::FAILURE;
        }

        $this->line($key);
        $this->getOutput()->getErrorStyle()->writeln('Restricted key created. Store it: <info>… | ./set-secret.sh MEILISEARCH_KEY</info>, then redeploy.');

        return self::SUCCESS;
    }
}
