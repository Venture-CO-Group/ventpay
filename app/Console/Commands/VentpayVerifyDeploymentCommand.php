<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks the things about a deployment that only the deployment can answer.
 *
 * Every item here is a HUMAN-QUEUE entry that no test can close, because the
 * answer lives in the database the application will actually run against — not
 * in the repository, and not in CI, where the role happens to be a superuser
 * and every privilege question answers itself.
 *
 * Run it against production BEFORE deploying. A failure here is a deployment
 * that would have stopped halfway, found at a time when stopping is free.
 */
final class VentpayVerifyDeploymentCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:verify-deployment {--connection=pgsql_owner : The connection migrations run as}';

    /** @var string */
    protected $description = 'Check what only a real deployment can answer (HUMAN-QUEUE #11, #49).';

    public function handle(): int
    {
        $failed = 0;

        $failed += $this->check(
            'btree_gist extension (HUMAN-QUEUE #49)',
            fn (): ?string => $this->canCreateExtension(),
        );

        $failed += $this->check(
            'the application role has no BYPASSRLS',
            fn (): ?string => $this->applicationRoleIsBounded(),
        );

        $failed += $this->check(
            'the application role cannot write tax rates',
            fn (): ?string => $this->taxRatesAreReadOnly(),
        );

        $failed += $this->check(
            'the outbound webhook signing secret is set and long enough',
            fn (): ?string => $this->webhookSecretIsUsable(),
        );

        $failed += $this->check(
            'every configured usage reference key is usable',
            fn (): ?string => $this->usageSecretIsUsable(),
        );

        $failed += $this->check(
            'no usage identity depends on a key that is gone',
            fn (): ?string => $this->everyUsedDigestKeyIsConfigured(),
        );

        if ($failed > 0) {
            $this->error("{$failed} check(s) failed. Deploying now would stop partway.");

            return self::FAILURE;
        }

        $this->info('The deployment can do what the migrations will ask of it.');

        return self::SUCCESS;
    }

    /**
     * @param  callable(): ?string  $check  null when it passes, the reason when it does not
     */
    private function check(string $name, callable $check): int
    {
        try {
            $problem = $check();
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }

        if ($problem === null) {
            $this->line("  ok    {$name}");

            return 0;
        }

        $this->line("  FAIL  {$name}");
        $this->line("        {$problem}");

        return 1;
    }

    private function canCreateExtension(): ?string
    {
        $connection = $this->database();

        /** @var object{installed: bool}|null $installed */
        $installed = $connection->selectOne(
            "select true as installed from pg_extension where extname = 'btree_gist'"
        );

        if ($installed !== null) {
            return null;
        }

        // Not installed, so the migration will try to create it. PostgreSQL 17
        // marks btree_gist as trusted, which means CREATE on the database is
        // enough and superuser is not — but that CREATE has to actually be
        // there, and in a managed service it often is not.
        // Available BEFORE allowed, and that order is the point. A managed
        // Postgres without the contrib package answers "yes, you may create
        // extensions" and then fails the create, which is exactly the
        // stops-halfway deployment this command exists to prevent.
        /** @var object{present: bool}|null $available */
        $available = $connection->selectOne(
            "select true as present from pg_available_extensions where name = 'btree_gist'"
        );

        if ($available === null) {
            return 'btree_gist is not available on this server at all. The tax rate table forbids '
                .'overlapping validity periods with an exclusion constraint, which needs it — ask the '
                .'database provider to install the contrib package.';
        }

        /** @var object{allowed: bool}|null $allowed */
        $allowed = $connection->selectOne(
            'select has_database_privilege(current_user, current_database(), ?) as allowed',
            ['CREATE']
        );

        return $allowed?->allowed === true
            ? null
            : 'btree_gist is available but this role cannot create it. Either grant CREATE on the '
                .'database, or have the provider install the extension.';
    }

    private function applicationRoleIsBounded(): ?string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        /** @var object{rolbypassrls: bool, rolsuper: bool}|null $row */
        $row = $this->database()->selectOne(
            'select rolbypassrls, rolsuper from pg_roles where rolname = ?',
            [$role]
        );

        if ($row === null) {
            return "The application role '{$role}' does not exist on this database.";
        }

        if ($row->rolsuper) {
            return "The application role '{$role}' is a superuser, so row level security does not apply to "
                .'it and the tenancy boundary is decoration.';
        }

        return $row->rolbypassrls
            ? "The application role '{$role}' has BYPASSRLS. Every tenant can read every other tenant."
            : null;
    }

    /**
     * Without this, outbound webhooks fail on every attempt — and until the
     * connection-error fix they failed SILENTLY, retrying for ever with
     * nothing dead-lettered and nothing raised. It is the default state of a
     * fresh deployment, which is exactly what this command is for.
     */
    private function webhookSecretIsUsable(): ?string
    {
        $secret = (string) Config::get('ventpay.webhooks.signing_secret');

        if ($secret === '') {
            return 'VENTPAY_WEBHOOK_SIGNING_SECRET is empty; no outbound webhook can be signed.';
        }

        if (strlen($secret) < 32) {
            return 'VENTPAY_WEBHOOK_SIGNING_SECRET is shorter than 32 characters; '
                .'every endpoint key derived from it would be guessable offline.';
        }

        return null;
    }

    /**
     * Without it every usage report raises, which is loud and correct — and a
     * fresh deployment's default state, which is what this command is for.
     */
    private function usageSecretIsUsable(): ?string
    {
        $keyId = (string) Config::get('ventpay.metering.reference_key_id');

        /** @var array<string, string> $keys */
        $keys = Config::get('ventpay.metering.reference_keys', []);

        $secret = (string) ($keys[$keyId] ?? '');

        if ($secret === '') {
            return "The current usage reference key '{$keyId}' has no secret configured; "
                .'no usage can be recorded.';
        }

        // EVERY non-empty slot, not just the current one. A lookup asks all of
        // them, so one short secret anywhere makes every usage report raise —
        // the endpoint is entirely dead — while a check that only read the
        // current key would print "ok" over it.
        foreach ($keys as $slot => $configured) {
            if ($configured !== '' && strlen($configured) < 32) {
                return "The usage reference secret for key '{$slot}' is shorter than 32 characters; "
                    .'the digests it makes would be guessable from a word list, and every usage '
                    .'report raises because the lookup asks this key too.';
            }
        }

        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,15}$/', $keyId) !== 1) {
            // The same rule `ReferenceDigest` enforces, and the same width the
            // column has. A seventeen-character or uppercase slot name passes
            // an emptiness-and-length check and then fails every single
            // `record()` — either on the pattern or on `varchar(16)`.
            return "The usage reference key id '{$keyId}' is not a label of up to sixteen "
                .'lowercase characters; every usage report would fail on it.';
        }

        return null;
    }

    private function taxRatesAreReadOnly(): ?string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        // Every write privilege, not just insert. UPDATE is the one that
        // matters most and was the one missing: "a rate change is a new row,
        // never an UPDATE" is what makes a document's tax_rate_id
        // reconstructible, and an UPDATE grant undoes it in place without
        // adding a single row anybody would notice.
        $granted = [];

        foreach (['insert', 'update', 'delete', 'truncate'] as $privilege) {
            /** @var object{granted: bool}|null $row */
            $row = $this->database()->selectOne(
                'select has_table_privilege(?, ?, ?) as granted',
                [$role, 'tax_rates', $privilege]
            );

            if ($row?->granted === true) {
                $granted[] = $privilege;
            }
        }

        return $granted === []
            ? null
            : "The application role '{$role}' can ".implode(', ', $granted).' tax rates. The table is '
                ."global — one tenant's bug would change every tenant's VAT — and a rate change is a new "
                .'row, never an edit of the one a document already cites.';
    }

    /**
     * Retiring a key frees exactly the references only that key spelled — the
     * one destructive act in an otherwise additive rotation. Nothing else says
     * how many those are, so an operator emptying a slot would find out from
     * an invoice.
     *
     * The identity table carries `force row level security`, which applies to
     * the owner too, so a plain read answers zero for every tenant. Lifting
     * FORCE inside a transaction that is then rolled back makes the count whole
     * without leaving the table changed; a role that cannot lift it gets told
     * so rather than a false all-clear.
     */
    private function everyUsedDigestKeyIsConfigured(): ?string
    {
        /** @var array<string, string> $keys */
        $keys = Config::get('ventpay.metering.reference_keys', []);

        $configured = array_keys(array_filter($keys, static fn (string $secret): bool => $secret !== ''));

        $database = $this->database();
        $database->beginTransaction();

        try {
            // BOUNDED. Lifting FORCE takes an ACCESS EXCLUSIVE lock, held for
            // the length of the count — and this command's own docblock says to
            // run it against production before deploying. Without a timeout it
            // waits for ever behind any open reader, and Postgres queues every
            // later reader and writer behind it too: `POST /v1/usage` stops
            // until the lock is granted. Measured. The worst case has to be a
            // FAILED CHECK, never a stopped endpoint.
            $database->statement('set local lock_timeout to 2000');
            $database->statement('set local statement_timeout to 30000');
            $database->statement('alter table usage_reference_digests no force row level security');

            /** @var list<object{digest_key_id: string, total: int}> $rows */
            $rows = $database->select(
                'select digest_key_id, count(*) as total from usage_reference_digests group by digest_key_id'
            );
        } catch (Throwable $e) {
            // The class, not the driver's message: a QueryException carries the
            // connection name, host, port and database, and this line goes into
            // a deployment report.
            return 'Cannot tell which usage reference keys are still in use ('
                .class_basename($e).'). Run this as the table owner, and not while '
                .'a long transaction is holding the identity table.';
        } finally {
            // Rolls back the lifted FORCE as well — DDL is transactional here,
            // which is the whole reason this is safe to do from a check.
            $database->rollBack();
        }

        $orphans = [];

        foreach ($rows as $row) {
            if (! in_array($row->digest_key_id, $configured, true)) {
                $orphans[] = $row->digest_key_id.' ('.$row->total.' identities)';
            }
        }

        return $orphans === []
            ? null
            : 'Usage identities were written under keys that are no longer configured: '
                .implode(', ', $orphans).'. Those batches can be reported and billed a second '
                .'time. Put the secrets back, or accept it deliberately.';
    }

    private function database(): ConnectionInterface
    {
        $name = $this->option('connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');
    }
}
