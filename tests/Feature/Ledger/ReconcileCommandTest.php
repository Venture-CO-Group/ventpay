<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationResult;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A napi futás. Két állítás számít benne igazán: hogy a TEGNAPI napot nézi, és
 * hogy egy bérlő hibája nem állítja meg a többit.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-04-02T04:10:00Z'));

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  list<string>  $failFor  a bérlő-azonosítók, amikre a futás elhasal
 */
function recording_reconciliation(array &$seen, array $failFor = []): void
{
    // A parancs a bérlő ÁLTAL HASZNÁLT devizákat kéri, nem az összes
    // regisztráltat — különben minden éjjel végigjárná a szolgáltató könyvét
    // bérlőnként és devizánként, olyan egyenlegekért, amik nem léteznek.
    app()->instance(SettledMovements::class, new class implements SettledMovements
    {
        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
            return [];
        }

        public function currenciesUsed(): array
        {
            return [new Currency('HUF', 0)];
        }
    });

    app()->instance(Reconciliation::class, new class($seen, $failFor) implements Reconciliation
    {
        /**
         * @param  list<array{tenant: ?string, from: string, until: string, currency: string}>  $seen
         * @param  list<string>  $failFor
         */
        public function __construct(private array &$seen, private readonly array $failFor) {}

        public function run(Carbon $from, Carbon $until, Currency $currency): ReconciliationResult
        {
            $tenant = app(TenantContext::class)->id();

            if (in_array($tenant, $this->failFor, true)) {
                throw new RuntimeException('a szolgáltató nem válaszolt');
            }

            $this->seen[] = [
                'tenant' => $tenant,
                'from' => $from->toIso8601String(),
                'until' => $until->toIso8601String(),
                'currency' => $currency->code,
            ];

            return new ReconciliationResult(
                runId: 'run',
                providerTotal: Money::of(0, $currency),
                recordedTotal: Money::of(0, $currency),
                ledgerTotal: null,
                findings: [],
            );
        }

        public function explain(string $itemId, string $explanation, string $explainedBy): void {}

        public function close(int $year, int $month, string $closedBy): void {}

        public function isClosed(int $year, int $month): bool
        {
            return false;
        }
    });
}

it('a TEGNAPI napot nézi, nem a mait', function () {
    // A szolgáltató könyvei egy napra nem zárulnak le, amíg a nap tart: egy
    // futó napot vizsgálva minden éjfél óta érkezett fizetés hiányzónak
    // látszana.
    $seen = [];
    recording_reconciliation($seen);

    $this->artisan('ventpay:reconcile')->assertSuccessful();

    expect($seen)->not->toBe([]);

    $windows = array_unique(array_map(fn (array $s): string => $s['from'].'/'.$s['until'], $seen));

    expect($windows)->toHaveCount(1)
        ->and(Carbon::parse($seen[0]['from'])->toDateString())->toBe('2026-04-01')
        ->and(Carbon::parse($seen[0]['until'])->toDateString())->toBe('2026-04-02');
});

it('minden bérlőt végigjár', function () {
    $seen = [];
    recording_reconciliation($seen);

    $this->artisan('ventpay:reconcile')->assertSuccessful();

    $tenants = array_values(array_unique(array_map(fn (array $s): string => (string) $s['tenant'], $seen)));

    sort($tenants);
    $expected = [$this->alpha->id, $this->beta->id];
    sort($expected);

    expect($tenants)->toBe($expected);
});

it('egy bérlő hibája nem állítja meg a többit — és a futás nem tesz úgy, mintha sikerült volna', function () {
    // Egy éjszakai szolgáltató-kimaradás különben azt jelentené, hogy EGY
    // bérlő sem lesz rekonciliálva, és erről az első hír egy hónap lesz, ami
    // nem zárható.
    Log::spy();

    $seen = [];
    recording_reconciliation($seen, failFor: [$this->alpha->id]);

    $this->artisan('ventpay:reconcile')->assertFailed();

    $tenants = array_values(array_unique(array_map(fn (array $s): string => (string) $s['tenant'], $seen)));

    expect($tenants)->toBe([$this->beta->id]);

    Log::shouldHaveReceived('error');
});

it('egyetlen bérlőre is futtatható', function () {
    $seen = [];
    recording_reconciliation($seen);

    $this->artisan('ventpay:reconcile', ['--tenant' => $this->beta->id])->assertSuccessful();

    $tenants = array_values(array_unique(array_map(fn (array $s): string => (string) $s['tenant'], $seen)));

    expect($tenants)->toBe([$this->beta->id]);
});

it('megadott nappal azt a napot nézi', function () {
    $seen = [];
    recording_reconciliation($seen);

    $this->artisan('ventpay:reconcile', ['--date' => '2026-03-15'])->assertSuccessful();

    expect(Carbon::parse($seen[0]['from'])->toDateString())->toBe('2026-03-15')
        ->and(Carbon::parse($seen[0]['until'])->toDateString())->toBe('2026-03-16');
});

it('a futás nem hagy bérlő-kötést maga után', function () {
    // A következő ütemezett munka különben az utolsó bérlő nevében írna.
    $seen = [];
    recording_reconciliation($seen);

    $this->artisan('ventpay:reconcile')->assertSuccessful();

    expect(app(TenantContext::class)->has())->toBeFalse();
});
