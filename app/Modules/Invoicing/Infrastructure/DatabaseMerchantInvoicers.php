<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicerProbe;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantInvoicer\ApiKeyRequired;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicerKeyStorageUnavailable;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicingMerchantNotLive;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerErrorCode;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerNotConfigured;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerStatus;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicing;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Domain\MerchantInvoicer\UnknownVatRateCode;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;

/**
 * ADR 0012 8., Connect V7a — see the contract and the table's migration.
 *
 * The agent key exists in plaintext only inside `configure()` (on its way into
 * the box) and inside `test()` (on its way to the probe). It is never logged,
 * audited, returned or put into an exception message.
 */
final readonly class DatabaseMerchantInvoicers implements MerchantInvoicers
{
    /** The one provider a merchant's invoicer can be today (ADR 0012 8.). */
    private const PROVIDER = 'szamlazz';

    /** @var array<string, class-string<MerchantInvoicerProbe>> */
    private const PROBES = [
        'null' => NullMerchantInvoicerProbe::class,
        'szamlazz' => SzamlazzMerchantInvoicerProbe::class,
    ];

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TaxRates $taxRates,
        private Container $container,
        private SecretSealer $sealer,
        private MerchantKeyReader $keys,
    ) {}

    public function view(string $merchantId): MerchantInvoicing
    {
        return $this->views([$merchantId])[$merchantId];
    }

    public function views(array $merchantIds): array
    {
        $views = array_fill_keys($merchantIds, MerchantInvoicing::notConfigured());

        if ($merchantIds === []) {
            return $views;
        }

        foreach ($this->table()->whereIn('merchant_id', $merchantIds)->get() as $row) {
            $views[(string) $row->merchant_id] = self::toView($row);
        }

        return $views;
    }

    public function configure(string $merchantId, string $merchantCountry, MerchantInvoicerSettings $settings, #[SensitiveParameter] ?string $agentKey): MerchantInvoicing
    {
        $this->assertRateCode($merchantCountry, $settings);

        // ADR 0014: with a usable ring the key goes to the KMS only. While the ring is not usable (production before
        // HUMAN-QUEUE #183 (c)), a write falls back to the legacy box, exactly as before M7.8b; migrate-merchant-keys
        // moves those rows later. With neither, the key is refused — and a settings change without a key needs neither.
        $secret = $agentKey === null ? null : new Secret($agentKey);
        $legacyBox = null;

        if ($secret !== null && ! $this->sealer->available()) {
            $legacyBox = MerchantSecretBox::fromConfig() ?? throw InvoicerKeyStorageUnavailable::make();
            // Loud, because it is a state to leave: the ring is the thing to fix (HUMAN-QUEUE #183 (c)). No key value.
            Log::warning('A merchant agent key was stored in the legacy form: the KMS key ring is not usable.', ['merchant_id' => $merchantId]);
        }

        $this->database->connection()->transaction(function () use ($merchantId, $settings, $secret, $agentKey, $legacyBox): void {
            $now = Date::now();
            $row = $this->table()->where('merchant_id', $merchantId)->lockForUpdate()->first();

            $columns = [
                'settings' => json_encode($settings->settingsArray(), JSON_THROW_ON_ERROR),
                'vat_status' => $settings->vatStatus->value,
                'default_vat_rate_code' => $settings->defaultVatRateCode,
                'updated_at' => $now,
            ];

            // The new key's columns for a row id: sealed under THAT row's binding. The old form is emptied — a
            // write never leaves a key in the Encrypter's form behind.
            $keyColumns = fn (string $rowId): array => $secret === null ? [] : ($legacyBox === null ? $this->sealedColumns($rowId, $secret, (string) $agentKey) : $this->legacyColumns($legacyBox, $merchantId, (string) $agentKey)) + [
                'key_set_at' => $now,
                // A new key has not been tested.
                'status' => MerchantInvoicerStatus::Configured->value,
                'last_error_code' => null,
            ];

            if ($row === null) {
                if ($secret === null) {
                    throw ApiKeyRequired::make();
                }

                // A concurrent first configuration (another key) may have
                // inserted since the read: then this one updates it.
                $rowId = (string) Str::uuid();
                $inserted = $this->table()->insertOrIgnore($columns + $keyColumns($rowId) + [
                    'id' => $rowId,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'merchant_id' => $merchantId,
                    'provider' => self::PROVIDER,
                    'created_at' => $now,
                ]);

                if ($inserted === 0) {
                    $winner = $this->table()->where('merchant_id', $merchantId)->lockForUpdate()->first(['id']);
                    $this->table()->where('merchant_id', $merchantId)->update($columns + $keyColumns((string) $winner?->id));
                }
            } else {
                $this->table()->where('merchant_id', $merchantId)->update($columns + $keyColumns((string) $row->id));
            }

            // The fact and the field names; the key never, the settings'
            // values neither (a prefix or block name can name a person).
            $this->audit->record(
                action: 'merchant_invoicer.configured',
                resourceType: 'merchant',
                resourceId: $merchantId,
                actor: $this->actors->actor(),
                changes: [
                    'key_changed' => $secret !== null,
                    'key_form' => $secret === null ? null : ($legacyBox === null ? 'kms' : 'legacy'),
                    'vat_status' => $settings->vatStatus->value,
                    'fields' => array_keys($settings->settingsArray()),
                ],
            );
        });

        return $this->view($merchantId);
    }

    public function remove(string $merchantId): void
    {
        $this->database->connection()->transaction(function () use ($merchantId): void {
            if ($this->table()->where('merchant_id', $merchantId)->delete() === 0) {
                return;
            }

            $this->audit->record(
                action: 'merchant_invoicer.removed',
                resourceType: 'merchant',
                resourceId: $merchantId,
                actor: $this->actors->actor(),
                changes: ['provider' => self::PROVIDER],
            );
        });
    }

    public function forget(string $merchantId, string $merchantStatus): void
    {
        if ($this->table()->where('merchant_id', $merchantId)->delete() === 0) {
            return;
        }

        $this->audit->record(
            action: 'merchant_invoicer.forgotten',
            resourceType: 'merchant',
            resourceId: $merchantId,
            actor: $this->actors->actor(),
            changes: ['merchant_status' => $merchantStatus],
        );
    }

    public function resealKeys(): array
    {
        $box = MerchantSecretBox::fromConfig() ?? throw InvoicerKeyStorageUnavailable::make();
        $result = ['resealed' => 0, 'unreadable' => 0, 'unreadable_merchant_ids' => []];

        $ids = $this->legacy()->where('key_id', '!=', $box->keyId())->pluck('merchant_id')->all();

        foreach ($ids as $merchantId) {
            $this->database->connection()->transaction(function () use ($box, $merchantId, &$result): void {
                $row = $this->table()->where('merchant_id', $merchantId)->lockForUpdate()->first(['key_ciphertext', 'key_id']);

                if ($row === null || $box->isCurrent((string) $row->key_ciphertext)) {
                    return;
                }

                $binding = $this->binding((string) $merchantId);

                try {
                    $sealed = $box->seal($binding, $box->open($binding, (string) $row->key_ciphertext));
                } catch (MerchantSecretUnreadable) {
                    // Named, so a person can ask that merchant for its key again.
                    $result['unreadable']++;
                    $result['unreadable_merchant_ids'][] = (string) $merchantId;

                    return;
                }

                $this->table()->where('merchant_id', $merchantId)->update([
                    'key_ciphertext' => $sealed,
                    'key_id' => $box->keyId(),
                    'updated_at' => Date::now(),
                ]);

                $this->audit->record(
                    action: 'merchant_invoicer.key_resealed',
                    resourceType: 'merchant',
                    resourceId: (string) $merchantId,
                    actor: $this->actors->actor(),
                    changes: ['from_key_id' => (string) $row->key_id, 'to_key_id' => $box->keyId()],
                );

                $result['resealed']++;
            });
        }

        return $result;
    }

    public function keyIdCounts(): array
    {
        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($this->legacy()->selectRaw('key_id, count(*) as n')->groupBy('key_id')->get() as $row) {
            $counts[(string) $row->key_id] = (int) $row->n;
        }

        return $counts;
    }

    public function test(string $merchantId): MerchantInvoicing
    {
        $row = $this->table()->where('merchant_id', $merchantId)->first(['id', 'key_ciphertext', 'key_sealed']);

        if ($row === null) {
            throw MerchantInvoicerNotConfigured::make();
        }

        $tested = MerchantKeyReader::storedText($row);
        $now = Date::now();

        if ($this->nullDriverInLiveWorld()) {
            // The Null driver answers every key: in the live world that is no
            // evidence the merchant's account works, so it is not `verified`.
            $this->recordTest($merchantId, $tested, [
                'status' => MerchantInvoicerStatus::NotChecked->value,
                'last_tested_at' => $now,
                'last_error_code' => null,
                'updated_at' => $now,
            ], 'not_checked');

            return $this->view($merchantId);
        }

        $outcome = $this->outcome($this->probe(), $merchantId, $row);
        $error = MerchantInvoicerErrorCode::fromOutcome($outcome);

        $this->recordTest($merchantId, $tested, array_filter([
            'status' => $error === null ? MerchantInvoicerStatus::Verified->value : MerchantInvoicerStatus::Failing->value,
            'last_tested_at' => $now,
            'last_success_at' => $error === null ? $now : null,
            'updated_at' => $now,
        ], static fn (mixed $v): bool => $v !== null) + ['last_error_code' => $error?->value], $outcome->value);

        return $this->view($merchantId);
    }

    /**
     * Writes a test's result only onto the key it tested: the UPDATE names
     * the ciphertext that was read. A key changed (or removed) while the
     * provider was being asked matches nothing — no status, no audit; the
     * new key stays `configured`, untested.
     *
     * @param  array<string, mixed>  $columns
     */
    private function recordTest(string $merchantId, string $tested, array $columns, string $outcome): void
    {
        $this->database->connection()->transaction(function () use ($merchantId, $tested, $columns, $outcome): void {
            $written = $this->table()
                ->where('merchant_id', $merchantId)
                ->where(fn (Builder $q) => $q->where('key_sealed', $tested)->orWhere(fn (Builder $q2) => $q2->whereNull('key_sealed')->where('key_ciphertext', $tested)))
                ->update($columns);

            if ($written === 0) {
                return;
            }

            $this->audit->record(
                action: 'merchant_invoicer.tested',
                resourceType: 'merchant',
                resourceId: $merchantId,
                actor: $this->actors->actor(),
                changes: ['outcome' => $outcome],
            );
        });
    }

    private function nullDriverInLiveWorld(): bool
    {
        return (string) Config::get('ventpay.invoicing.merchant.driver', 'null') === 'null' && $this->tenants->mode()->isLive();
    }

    /**
     * The probe this world may use. The live world reaches a real provider
     * only with INVOICING_MERCHANT_LIVE — refused here, at run time, before
     * anything is opened or sent (ADR 0012 10.).
     */
    private function probe(): MerchantInvoicerProbe
    {
        $driver = (string) Config::get('ventpay.invoicing.merchant.driver', 'null');

        if (! array_key_exists($driver, self::PROBES)) {
            throw new RuntimeException("No merchant invoicer driver named '{$driver}' exists.");
        }

        if ($driver !== 'null' && $this->tenants->mode()->isLive() && Config::get('ventpay.live.invoicing_merchant') !== true) {
            throw InvoicingMerchantNotLive::make();
        }

        return $this->container->make(self::PROBES[$driver]);
    }

    private function outcome(MerchantInvoicerProbe $probe, string $merchantId, object $row): ConnectionOutcome
    {
        // A key that cannot be opened — no ring or secrets key, another row's text, a key rotated away — is one
        // the merchant must set again.
        $agentKey = $this->keys->open($row, $merchantId);

        return $agentKey === null ? ConnectionOutcome::NotConfigured : $probe->check($agentKey);
    }

    private function assertRateCode(string $country, MerchantInvoicerSettings $settings): void
    {
        if ($settings->vatStatus !== MerchantVatStatus::VatRegistered) {
            return;
        }

        // The table says which kinds exist and are in force — not this code
        // (11th prohibition).
        $rate = $this->taxRates->inForce(strtoupper($country), (string) $settings->defaultVatRateCode, Date::now()->format('Y-m-d'));

        if ($rate === null) {
            throw UnknownVatRateCode::make();
        }
    }

    private function binding(string $merchantId): MerchantSecretBinding
    {
        return MerchantSecretBinding::agentKey($this->tenants->id(), $this->tenants->mode()->isLive(), $merchantId);
    }

    private static function toView(object $row): MerchantInvoicing
    {
        $at = static fn (mixed $v): ?CarbonImmutable => $v === null ? null : CarbonImmutable::parse((string) $v);

        return new MerchantInvoicing(
            status: MerchantInvoicerStatus::from((string) $row->status),
            keyHint: (string) $row->key_hint,
            keySetAt: $at($row->key_set_at),
            lastTestedAt: $at($row->last_tested_at),
            lastSuccessAt: $at($row->last_success_at),
            lastErrorCode: $row->last_error_code === null ? null : MerchantInvoicerErrorCode::from((string) $row->last_error_code),
        );
    }

    public function migrateKeysToKms(bool $clearLegacy): array
    {
        if (! $this->sealer->available()) {
            throw InvoicerKeyStorageUnavailable::make();
        }

        $result = ['migrated' => 0, 'cleared' => 0, 'unreadable' => 0, 'unreadable_merchant_ids' => []];

        foreach ($this->table()->pluck('merchant_id')->all() as $merchantId) {
            $this->database->connection()->transaction(function () use ($merchantId, $clearLegacy, &$result): void {
                $row = $this->table()->where('merchant_id', $merchantId)->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                $merchantId = (string) $merchantId;

                if ($row->key_sealed === null && $row->key_ciphertext !== null) {
                    $plain = $this->keys->open($row, $merchantId);

                    if ($plain === null) {
                        $result['unreadable']++;
                        $result['unreadable_merchant_ids'][] = $merchantId;

                        return;
                    }

                    try {
                        $sealed = $this->sealer->seal(new Secret($plain), $this->keys->binding((string) $row->id));
                    } catch (SealRefused) {
                        throw InvoicerKeyStorageUnavailable::make();
                    }

                    $kid = (string) $this->sealer->keyIdOf($sealed);
                    $this->table()->where('id', $row->id)->update(['key_sealed' => $sealed, 'key_kid' => $kid, 'updated_at' => Date::now()]);
                    $row->key_sealed = $sealed;

                    $this->audit->record(
                        action: 'merchant_invoicer.key_migrated',
                        resourceType: 'merchant',
                        resourceId: $merchantId,
                        actor: $this->actors->actor(),
                        changes: ['from_key_id' => (string) $row->key_id, 'to_kid' => $kid],
                    );
                    $result['migrated']++;
                }

                if ($clearLegacy && $row->key_sealed !== null && $row->key_ciphertext !== null) {
                    // Only where the KMS form opens: the old form is the one copy a failing ring has not eaten.
                    try {
                        $this->sealer->open((string) $row->key_sealed, $this->keys->binding((string) $row->id));
                    } catch (SealRefused) {
                        $result['unreadable']++;
                        $result['unreadable_merchant_ids'][] = $merchantId;

                        return;
                    }

                    $this->table()->where('id', $row->id)->update(['key_ciphertext' => null, 'key_id' => null, 'updated_at' => Date::now()]);

                    $this->audit->record(
                        action: 'merchant_invoicer.legacy_key_cleared',
                        resourceType: 'merchant',
                        resourceId: $merchantId,
                        actor: $this->actors->actor(),
                        changes: ['from_key_id' => (string) $row->key_id],
                    );
                    $result['cleared']++;
                }
            });
        }

        return $result;
    }

    /**
     * The key in the Encrypter's form (no ring yet): the KMS form is emptied, so a row holds one form only.
     *
     * @return array<string, mixed>
     */
    private function legacyColumns(MerchantSecretBox $box, string $merchantId, string $plain): array
    {
        return [
            'key_ciphertext' => $box->seal($this->binding($merchantId), $plain),
            'key_id' => $box->keyId(),
            'key_hint' => mb_substr($plain, -4),
            'key_sealed' => null,
            'key_kid' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function sealedColumns(string $rowId, Secret $secret, string $plainForHint): array
    {
        try {
            $sealed = $this->sealer->seal($secret, $this->keys->binding($rowId));
        } catch (SealRefused) {
            throw InvoicerKeyStorageUnavailable::make();
        }

        return [
            'key_sealed' => $sealed,
            'key_kid' => (string) $this->sealer->keyIdOf($sealed),
            'key_ciphertext' => null,
            'key_id' => null,
            'key_hint' => mb_substr($plainForHint, -4),
        ];
    }

    /** Rows still in the Encrypter's form only. */
    private function legacy(): Builder
    {
        return $this->table()->whereNotNull('key_ciphertext')->whereNull('key_sealed');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('merchant_invoicer_accounts');
    }
}
