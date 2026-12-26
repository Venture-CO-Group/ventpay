<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\CountsMerchantSecretKeys;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Http\Middleware\SeparateHostedOnboardingOrigin;
use App\Modules\Payments\Providers\PaymentsServiceProvider;
use App\Modules\Platform\Application\Secrets\SealerUnavailable;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Process\Process;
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
    use CountsMerchantSecretKeys;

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
            'CONNECT_LIVE only together with PAYMENTS_LIVE (ADR 0012 10.)',
            fn (): ?string => Config::get('ventpay.live.connect') === true && Config::get('ventpay.live.payments') !== true
                ? PaymentsServiceProvider::CONNECT_WITHOUT_PAYMENTS
                : null,
        );

        $failed += $this->check(
            'the application role has no BYPASSRLS',
            fn (): ?string => $this->applicationRoleIsBounded(),
        );

        $failed += $this->check(
            'the application role can refresh the ledger snapshot, through the owner only (HUMAN-QUEUE #11)',
            fn (): ?string => $this->snapshotRefreshRunsAsTheOwner(),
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

        $failed += $this->check(
            'the configured gateway endpoint says which world it is in',
            fn (): ?string => $this->gatewayEndpointIsNamed(),
        );

        $failed += $this->check(
            'no live switch before rows are kept apart by mode (ADR 0004, U2b)',
            fn (): ?string => $this->liveOnlyWithModeIsolation(),
        );

        $failed += $this->check(
            'FX_LIVE reads the MNB, and a recent quotation is loaded (HUMAN-QUEUE #38, #5)',
            fn (): ?string => $this->fxLiveHasASource(),
        );

        $failed += $this->check(
            'INVOICING_LIVE has every issuer company fact filled in (HUMAN-QUEUE #111)',
            fn (): ?string => $this->issuersAreComplete(),
        );

        $failed += $this->check(
            'VENTPAY_TERMS_URL names the published ÁSZF version the mandate quotes (HUMAN-QUEUE #113)',
            fn (): ?string => $this->termsUrlIsThePublishedVersion(),
        );

        $failed += $this->check(
            'The Connect webhook secret differs from the platform webhook secret, per world (ADR 0012 11.)',
            fn (): ?string => $this->connectWebhookSecretIsItsOwn(),
        );

        $failed += $this->check(
            'The hosted onboarding has its own origin, and the session cookie does not reach it (owner decision 2026-12-12)',
            fn (): ?string => $this->hostedOnboardingHasItsOwnOrigin(),
        );

        $failed += $this->check(
            'The merchant secrets key is set, 32 bytes, and not the APP_KEY (HUMAN-QUEUE #155 (a))',
            fn (): ?string => $this->merchantSecretsKeyIsUsable(),
        );

        $failed += $this->check(
            'Every merchant invoicer key is sealed under the current or a previous secrets key (HUMAN-QUEUE #155 (a))',
            fn (): ?string => $this->noMerchantKeyUnderAnUnknownSecretsKey(),
        );

        $failed += $this->check(
            'INVOICING_MERCHANT_LIVE only together with CONNECT_LIVE (ADR 0012 8., 10.)',
            fn (): ?string => Config::get('ventpay.live.invoicing_merchant') === true && Config::get('ventpay.live.connect') !== true
                ? 'INVOICING_MERCHANT_LIVE is on while CONNECT_LIVE is off; a merchant invoice follows a merchant payment, which cannot happen.'
                : null,
        );

        $failed += $this->check(
            'connector-secret KMS (ADR 0014): the sealer is available when a ring is configured',
            fn (): ?string => $this->kmsSealerIsAvailable(),
        );

        $failed += $this->check(
            'connector-secret KMS (ADR 0014): php-fpm can reach FFI (ffi.enable=preload and an opcache.preload that loads the binding)',
            fn (): ?string => $this->kmsBindingIsPreloaded(),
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
            // A QueryException's message carries the connection name, host,
            // port and database, and this line goes into a deployment report.
            // Checks sanitise their own returned reasons; this is the path for
            // the ones that did not get the chance.
            $problem = $e instanceof QueryException
                ? 'The check could not run (QueryException).'
                : $e->getMessage();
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
     * The scheduler refreshes the ledger snapshot as the application role
     * every 15 minutes; only the snapshot's owner may refresh it. Without the
     * owner-run function the refresh failed for two months unnoticed (#11).
     */
    private function snapshotRefreshRunsAsTheOwner(): ?string
    {
        /** @var object{definer: bool, owned: bool, app_exec: bool, public_exec: bool}|null $row */
        $row = $this->database()->selectOne(<<<'SQL'
            select p.prosecdef as definer,
                   p.proowner = (select relowner from pg_class where oid = 'public.ledger_balances_snapshot'::regclass) as owned,
                   has_function_privilege(?, p.oid, 'execute') as app_exec,
                   has_function_privilege('public', p.oid, 'execute') as public_exec
              from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and p.proname = 'refresh_ledger_balances_snapshot'
        SQL, [(string) Config::get('ventpay.tenancy.app_role')]);

        return match (true) {
            $row === null => 'refresh_ledger_balances_snapshot() is missing: the scheduled refresh cannot run as the application role.',
            ! $row->definer || ! $row->owned => 'refresh_ledger_balances_snapshot() is not a SECURITY DEFINER function of the snapshot\'s owner.',
            $row->public_exec => 'refresh_ledger_balances_snapshot() is executable by PUBLIC.',
            ! $row->app_exec => 'The application role may not execute refresh_ledger_balances_snapshot().',
            default => null,
        };
    }

    /**
     * The two endpoints are told apart by their secrets alone: one secret for
     * both would let a platform event pass as a Connect event and back.
     */
    private function hostedOnboardingHasItsOwnOrigin(): ?string
    {
        $url = trim((string) Config::get('ventpay.connect.hosted_onboarding_url'));
        $onboarding = SeparateHostedOnboardingOrigin::host($url);
        $app = SeparateHostedOnboardingOrigin::host((string) Config::get('app.url'));

        // Empty is closed (404 everywhere, no hosted session) — fine until
        // Connect is live, where the merchant needs the page.
        if ($url === '') {
            return Config::get('ventpay.live.connect') === true
                ? 'VENTPAY_HOSTED_ONBOARDING_URL is empty while CONNECT_LIVE is on; the hosted onboarding has no origin.'
                : null;
        }

        if ($onboarding === null) {
            return 'VENTPAY_HOSTED_ONBOARDING_URL names no host.';
        }

        if (app()->environment('production') && strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return 'VENTPAY_HOSTED_ONBOARDING_URL must be https in production.';
        }

        if ($onboarding === $app) {
            return "VENTPAY_HOSTED_ONBOARDING_URL is on the application's own host ({$app}); the provider's script must not run on the admin's origin.";
        }

        $domain = ltrim(strtolower((string) Config::get('session.domain')), '.');

        if ($domain !== '' && ($onboarding === $domain || str_ends_with($onboarding, '.'.$domain))) {
            return "SESSION_DOMAIN ({$domain}) would send the admin session cookie to {$onboarding}; leave it empty (host-only).";
        }

        return null;
    }

    private function connectWebhookSecretIsItsOwn(): ?string
    {
        foreach (['' => 'test', 'live_' => 'live'] as $prefix => $world) {
            $platform = (string) Config::get("ventpay.payments.stripe.{$prefix}webhook_secret");
            $connect = (string) Config::get("ventpay.payments.stripe.{$prefix}connect_webhook_secret");

            if ($platform !== '' && $connect !== '' && hash_equals($platform, $connect)) {
                return "The {$world} Connect webhook secret equals the platform webhook secret; the two endpoints must not share one.";
            }
        }

        return null;
    }

    /**
     * The merchants' invoicer keys are sealed under it (V7a). Missing, no
     * merchant can set a key; malformed, none can be opened; the APP_KEY,
     * and the two secrets stop being separate. Says nothing about the value.
     */
    private function kmsRingIsConfigured(): bool
    {
        return trim((string) Config::get('ventpay.kms.keys', '')) !== '';
    }

    /**
     * With a ring configured, a Null sealer is a deployment that silently cannot open what it holds. This runs in
     * the ops container (CLI): it proves the library, the ring and a seal/open round trip — and the next check
     * covers what is different in php-fpm.
     */
    private function kmsSealerIsAvailable(): ?string
    {
        if (! $this->kmsRingIsConfigured()) {
            return null;
        }

        $sealer = app(SecretSealer::class);

        if (! $sealer->available()) {
            return 'VENTPAY_KMS_KEYS is set, but no sealer can be built: '.SealerUnavailable::message($sealer);
        }

        $zero = '00000000-0000-7000-8000-000000000000';
        $binding = new SecretBinding($zero, Mode::Test, SecretBinding::GATEWAY, $zero, 'probe');
        $probe = bin2hex(random_bytes(8));

        try {
            $roundTrip = $sealer->open($sealer->seal(new Secret($probe), $binding), $binding)->reveal() === $probe;
        } catch (Throwable) {
            $roundTrip = false;
        }

        return $roundTrip ? null : 'The sealer is built, but a seal and open round trip fails.';
    }

    /**
     * What the CLI proof above does NOT cover. `ffi.enable=preload` lets FFI run in the CLI (this process) but, in
     * php-fpm, only inside preloaded code; if `opcache.preload` is missing or does not load the binding, php-fpm would
     * bind the Null sealer while this container reports a working one. So: the setting, the file, and a child PHP
     * that preloads exactly that file and must find the binding class declared.
     */
    private function kmsBindingIsPreloaded(): ?string
    {
        if (! $this->kmsRingIsConfigured()) {
            return null;
        }

        $ffi = strtolower(trim((string) ini_get('ffi.enable')));

        if (in_array($ffi, ['', '0', 'false', 'off', 'no'], true)) {
            return "ffi.enable is '{$ffi}': php-fpm cannot use the crypto-core binding. Set ffi.enable=preload.";
        }

        $preload = (string) ini_get('opcache.preload');

        if ($preload === '' || ! is_file($preload)) {
            return 'opcache.preload is not set to a readable file: with ffi.enable=preload php-fpm would refuse the crypto-core binding and bind the Null sealer.';
        }

        $user = function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $child = new Process([
            PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.preload='.$preload,
            ...($user === '' ? [] : ['-d', 'opcache.preload_user='.$user]),
            '-r', 'exit(class_exists("Venture\\Crypto\\VentureCrypto", false) ? 0 : 3);',
        ], timeout: 30);
        $child->run();

        return $child->isSuccessful() ? null : 'opcache.preload does not load the crypto-core binding (a PHP that preloads '.basename($preload).' does not have Venture\\Crypto\\VentureCrypto): php-fpm would bind the Null sealer.';
    }

    private function merchantSecretsKeyIsUsable(): ?string
    {
        $key = trim((string) Config::get('ventpay.invoicing.merchant.secrets_key', ''));

        if ($key === '') {
            return 'VENTPAY_MERCHANT_SECRETS_KEY is empty; no merchant invoicer key can be accepted. '
                .'Set one: echo "base64:$(openssl rand -base64 32)" | ./set-secret.sh VENTPAY_MERCHANT_SECRETS_KEY';
        }

        if (! MerchantSecretBox::isUsableKey($key)) {
            return 'VENTPAY_MERCHANT_SECRETS_KEY is not "base64:" followed by 32 bytes.';
        }

        if (hash_equals(trim((string) Config::get('app.key', '')), $key)) {
            return 'VENTPAY_MERCHANT_SECRETS_KEY is the APP_KEY; it must be a key of its own.';
        }

        $previous = array_filter(array_map('trim', explode(',', (string) Config::get('ventpay.invoicing.merchant.previous_secrets_keys', ''))));

        foreach ($previous as $old) {
            if (! MerchantSecretBox::isUsableKey($old)) {
                return 'VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS holds a value that is not "base64:" followed by 32 bytes.';
            }
        }

        return null;
    }

    /**
     * Without this, outbound webhooks fail on every attempt — and until the
     * connection-error fix they failed SILENTLY, retrying for ever with
     * nothing dead-lettered and nothing raised. It is the default state of a
     * fresh deployment, which is exactly what this command is for.
     */
    /**
     * A key sealed under a secrets key that is neither current nor among the
     * previous ones cannot be opened by anything: a rotation lost it (the
     * previous list was cleared too early, or the key was replaced). A count,
     * never an id or a key. Unconfigured or malformed keys are the check above.
     */
    private function noMerchantKeyUnderAnUnknownSecretsKey(): ?string
    {
        try {
            $box = MerchantSecretBox::fromConfig();
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($box === null) {
            return null;
        }

        $unknown = $this->merchantSecretKeyCounts($box)['unknown'];

        return $unknown === 0
            ? null
            : "{$unknown} merchant invoicer key(s) are sealed under a key that is neither current nor previous; "
                .'they cannot be opened (ventpay:merchant-secrets-status).';
    }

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

        // EVERY slot again, for the same reason the length is checked on every
        // slot: a lookup asks them all, so a bad name anywhere kills every
        // report. Measured on a non-current slot: this command printed "ok" and
        // exited zero while `record()` died on `varchar(16)` and handed the
        // caller a driver exception carrying the connection's host and port.
        /** @var int|string $slot */
        foreach (array_merge([$keyId], array_keys($keys)) as $slot) {
            // `(string)` at the use, not at the assignment: a decimal array key
            // is an int however it was written, so a slot named `2026` is an
            // int here — and under strict types it reaches `ReferenceDigest` as
            // a TypeError on every report, while this check says "ok".
            if (preg_match('/^[a-z][a-z0-9_-]{0,15}$/', (string) $slot) !== 1) {
                return "The usage reference key id '{$slot}' is not a label of up to sixteen "
                    .'lowercase characters; every usage report would fail on it.';
            }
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
     * how many those are, so an operator emptying a slot would find out from an
     * invoice.
     *
     * READ UNDER THE POLICY, tenant by tenant. The obvious version lifted
     * `force row level security` for the length of a single global count, and
     * that took an ACCESS EXCLUSIVE lock on the identity table — in a command
     * whose own docblock says to run it against production. Measured: an
     * ordinary `POST /v1/usage` blocked behind it until its own statement
     * timeout, and any open reader made the check itself answer "cannot tell".
     * A check that cannot pass under live traffic is a check people learn to
     * ignore. Binding each tenant in turn asks exactly what the policies allow,
     * takes no lock and changes no schema.
     */
    private function everyUsedDigestKeyIsConfigured(): ?string
    {
        /** @var array<array-key, string> $keys */
        $keys = Config::get('ventpay.metering.reference_keys', []);

        $configured = [];

        foreach ($keys as $slot => $secret) {
            if ($secret !== '') {
                $configured[] = (string) $slot;
            }
        }

        $database = $this->database();
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $modeVariable = (string) Config::get('ventpay.tenancy.mode_variable');
        $orphans = [];

        try {
            /** @var list<object{id: string}> $tenants */
            $tenants = $database->select('select id from tenants');

            // Tenant AND world: under the application role the mode policy
            // (ADR 0004) shows one world at a time, and a key either world
            // still stands on must not be retired.
            foreach ($tenants as $tenant) {
                foreach (['false', 'true'] as $livemode) {
                    $database->statement('select set_config(?, ?, false), set_config(?, ?, false)', [$variable, $tenant->id, $modeVariable, $livemode]);

                    /** @var list<object{digest_key_id: string, total: int}> $rows */
                    // And the tombstones of compacted token keys (M6.6d), signed with
                    // the same secrets: retiring a slot they still stand on would let
                    // a retried consumption key deduct a second time.
                    $rows = $database->select(
                        'select digest_key_id, count(*) as total from (
                        select digest_key_id from usage_reference_digests
                        union all
                        select key_id as digest_key_id from token_compacted_keys
                     ) as signed group by digest_key_id'
                    );

                    foreach ($rows as $row) {
                        if (! in_array($row->digest_key_id, $configured, true)) {
                            $orphans[$row->digest_key_id] = ($orphans[$row->digest_key_id] ?? 0) + (int) $row->total;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // The class, not the driver's message: a QueryException carries the
            // connection name, host, port and database, and this line goes into
            // a deployment report.
            return 'Cannot tell which usage reference keys are still in use ('.class_basename($e).').';
        } finally {
            try {
                $database->statement('select set_config(?, ?, false), set_config(?, ?, false)', [$variable, '', $modeVariable, '']);
            } catch (Throwable) {
                // The session ends with the command, and the safe direction is
                // the one this was heading in anyway — an unset variable is a
                // closed policy, not an open one. What must not happen is a
                // failed cleanup REPLACING the sanitised answer above: PHP lets
                // an exception from `finally` win over the `catch` return, and
                // then the driver's message — connection name, host, port,
                // database — goes into the deployment report after all.
            }
        }

        if ($orphans === []) {
            return null;
        }

        $described = [];

        foreach ($orphans as $slot => $total) {
            $described[] = $slot.' ('.$total.' identities)';
        }

        // Carefully worded: the diagnostic runs on the NAME, not the secret. A
        // slot that was merely renamed still has its secret live somewhere, and
        // then nothing was freed — the count is the same either way, and only
        // the operator knows which happened.
        return 'Usage identities were written under key ids that are no longer configured: '
            .implode(', ', $described).'. If those secrets are gone, the batches behind them can '
            .'be reported and billed a second time; if the slot was only renamed and its secret '
            .'lives on under another name, nothing was freed. Check which of the two it is.';
    }

    /**
     * The second gateway derives live-ness from its endpoint HOST, so an
     * unset or unrecognised endpoint is not a detail — it decides whether the
     * configured key moves real money. The default is the sandbox, which is
     * the safe direction and therefore the one an operator forgets to change.
     */
    private function gatewayEndpointIsNamed(): ?string
    {
        if (app(GatewayProviders::class)->configured() !== 'simplepay') {
            return null;
        }

        $endpoint = (string) Config::get('ventpay.payments.simplepay.endpoint');
        $host = parse_url($endpoint, PHP_URL_HOST);

        return match ($host) {
            'secure.simplepay.hu', 'sandbox.simplepay.hu' => null,
            default => "The SimplePay endpoint host '".(is_string($host) ? $host : '')."' is neither "
                .'the live nor the sandbox one, so nothing can say whether this deployment moves real money.',
        };
    }

    private function database(): ConnectionInterface
    {
        $name = $this->option('connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');
    }

    /**
     * A live switch before U2b would write live rows with `livemode = false` —
     * the column default of release A — and the append-only ledger cannot be
     * relabelled afterwards (U2a security review). The owner decided
     * (2026-10-14) that U2b precedes ALL FOUR switches, not only payments: the
     * gate is the policy U2b installs, and until it is on the ledger any live
     * switch stops the deploy here. U2b ships in two parts; the gate opens
     * only once both are in.
     */
    private function liveOnlyWithModeIsolation(): ?string
    {
        $on = array_keys(array_filter([
            'PAYMENTS_LIVE' => Config::get('ventpay.live.payments') === true,
            'INVOICING_LIVE' => Config::get('ventpay.live.invoicing') === true,
            'LEDGER_AUTHORITATIVE' => Config::get('ventpay.live.ledger_authoritative') === true,
            'FX_LIVE' => Config::get('ventpay.live.fx') === true,
        ]));

        if ($on === []) {
            return null;
        }

        $isolated = $this->database()->table('pg_policies')
            ->where('tablename', 'journal_lines')
            ->where('policyname', 'mode_isolation')
            ->exists();

        // And the gateway half (U2b-2): until an inbound event carries the
        // mode of the secret that verified it, the webhook processor binds
        // test — right while there is one (test) webhook secret, wrong the
        // moment a live one exists.
        $eventsCarryMode = $this->database()->table('information_schema.columns')
            ->where('table_name', 'gateway_events')
            ->where('column_name', 'livemode')
            ->exists();

        return $isolated && $eventsCarryMode
            ? null
            : implode(', ', $on).' on, but the mode isolation of ADR 0004 (U2b) is not complete: live rows would be written as test. Turn it off until U2b is deployed.';
    }

    /**
     * Without a source the system converts nothing (#38): every foreign
     * currency document refuses with FxRateTooOld. With FX_LIVE on that is a
     * deployment that cannot do what it was switched on for — said here, not
     * by the first refused invoice. Run `ventpay:load-fx-rates` once first.
     */
    private function fxLiveHasASource(): ?string
    {
        if (Config::get('ventpay.live.fx') !== true) {
            return null;
        }

        if (Config::get('ventpay.fx.provider') !== 'mnb') {
            return 'FX_LIVE is on but FX_PROVIDER is not mnb: no conversion would ever find a quotation.';
        }

        $since = now('Europe/Budapest')->subDays(max(1, (int) Config::get('ventpay.fx.max_stale_days', 5)))->toDateString();

        $fresh = $this->database()->table('fx_rates')
            ->where('source', 'mnb')
            ->where('quote_date', '>=', $since)
            ->exists();

        return $fresh
            ? null
            : "FX_LIVE is on but no MNB quotation since {$since} is loaded: run ventpay:load-fx-rates and check the daily schedule.";
    }

    /**
     * The Számlázz.hu seller block comes from the account behind the agent
     * key, not from this file — but the preview, the documents and a person
     * comparing the two read it (#110, #111). A placeholder left in it is a
     * company fact nobody filled in.
     */
    private function issuersAreComplete(): ?string
    {
        if (Config::get('ventpay.live.invoicing') !== true) {
            return null;
        }

        $issuers = app(Issuers::class);
        $keys = array_values(array_unique([
            (string) Config::get('ventpay.invoicing.default_issuer'),
            ...array_values(array_map('strval', (array) Config::get('ventpay.invoicing.tenant_issuers', []))),
        ]));
        $problems = [];

        foreach ($keys as $key) {
            $tenant = array_search($key, (array) Config::get('ventpay.invoicing.tenant_issuers', []), true);
            $issuer = $issuers->forTenant(is_string($tenant) ? $tenant : '__default__');
            $missing = $issuer->missing();

            if ($missing !== []) {
                $problems[] = "{$issuer->name}: ".implode(', ', $missing);
            }
        }

        return $problems === [] ? null : 'Issuer company facts missing — '.implode('; ', $problems).' (config/issuers/).';
    }

    /**
     * The checkout's acceptance sentence and the mandate quote
     * `ventpay.payments.terms.version`; the address beside them must be the
     * permanent page of exactly that version (`/aszf/{version}`), or the
     * evidence would name one text while linking another. Empty: no terms
     * are asked for, nothing to check. A tenant's own terms
     * (`ventpay:set-tenant-terms`) are not this setting.
     */
    private function termsUrlIsThePublishedVersion(): ?string
    {
        $url = (string) Config::get('ventpay.payments.terms.url', '');

        if ($url === '') {
            return null;
        }

        $version = (string) Config::get('ventpay.payments.terms.version');
        // Read as an array: the version has a dot, which a config path would split.
        $versions = (array) Config::get('ventpay.legal.documents.aszf.versions', []);
        $permalink = rtrim((string) Config::get('ventpay.legal.base_url'), '/').'/'.Config::get('ventpay.legal.documents.aszf.path').'/'.$version;

        if (! array_key_exists($version, $versions) || $url !== $permalink) {
            return "VENTPAY_TERMS_URL must be the permalink of version {$version}: {$permalink}.";
        }

        return null;
    }
}
