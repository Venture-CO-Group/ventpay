<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The gateway account's own stop/resume history (HUMAN-QUEUE #95 b, e; owner
 * decision of 2026-10-01): a stored, append-only record of every stop and
 * resume — `gateway_accounts.new_charges_stopped_at` alone only ever holds
 * the CURRENT stop, overwritten the moment the account resumes, and both (b)
 * the resumed account's extended first-charge window and (e) the dunning
 * ladder's excluded stopped time need the whole history, not just today's.
 */
beforeEach(function () {
    // The charging driver this deployment actually uses — `intervals()` is
    // filtered to it (PR #101 review, BLOCKING B2), the same predicate
    // `DatabasePayments::takesNewCharges()` uses.
    config()->set('ventpay.payments.driver', 'stripe');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->accountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->switch = app(GatewayAccountSwitch::class);
    $this->history = app(GatewayStopHistory::class);
});

afterEach(fn () => Carbon::setTestNow());

it('a tábla egyetlen oszlopa sem tarthat titkot, és kizárólag insert-et enged', function () {
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'gateway_account_stops')
        ->pluck('column_name')
        ->all();

    sort($columns);

    expect($columns)->toBe([
        'created_at', 'event', 'gateway_account_id', 'id', 'occurred_at', 'seq', 'tenant_id', 'updated_at',
    ]);

    $privileges = DB::table('information_schema.role_table_grants')
        ->where('table_name', 'gateway_account_stops')
        ->where('grantee', config('ventpay.tenancy.app_role'))
        ->pluck('privilege_type')
        ->map(fn (string $p): string => strtolower($p))
        ->sort()
        ->values()
        ->all();

    expect($privileges)->toBe(['insert', 'select']);
});

it('leállítás egy „stopped" sort ír, visszaengedés egy „resumed" sort — nem módosítja az előzőt', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'karbantartás');

    Carbon::setTestNow(Carbon::parse('2026-05-03T10:00:00Z'));
    $this->switch->resumeNewCharges($this->accountId, 'vége');

    $rows = DB::table('gateway_account_stops')->orderBy('occurred_at')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->event)->toBe('stopped')
        ->and(Carbon::parse((string) $rows[0]->occurred_at)->equalTo(Carbon::parse('2026-05-01T10:00:00Z')))->toBeTrue()
        ->and($rows[1]->event)->toBe('resumed')
        ->and(Carbon::parse((string) $rows[1]->occurred_at)->equalTo(Carbon::parse('2026-05-03T10:00:00Z')))->toBeTrue();
});

it('egy már leállított fiók ismételt leállítása nem ír újabb sort — idempotens', function () {
    $this->switch->stopNewCharges($this->accountId, 'ok 1');
    $this->switch->stopNewCharges($this->accountId, 'ok 2');
    $this->switch->stopNewCharges($this->accountId, 'ok 3');

    expect(DB::table('gateway_account_stops')->count())->toBe(1);
});

it('a történet lezárt és NYITOTT intervallumot is visszaad', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'első leállás');

    Carbon::setTestNow(Carbon::parse('2026-05-02T00:00:00Z'));
    $this->switch->resumeNewCharges($this->accountId, 'első visszaengedés');

    Carbon::setTestNow(Carbon::parse('2026-05-10T00:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'második leállás');
    // Nincs visszaengedve — ez a sor a jelenben is áll.

    Carbon::setTestNow(Carbon::parse('2026-05-15T00:00:00Z'));
    $intervals = $this->history->intervals();

    expect($intervals)->toHaveCount(2);

    usort($intervals, fn (StopInterval $a, StopInterval $b): int => $a->stoppedAt->timestamp <=> $b->stoppedAt->timestamp);

    expect($intervals[0]->stoppedAt->equalTo(Carbon::parse('2026-05-01T00:00:00Z')))->toBeTrue()
        ->and($intervals[0]->resumedAt?->equalTo(Carbon::parse('2026-05-02T00:00:00Z')))->toBeTrue()
        ->and($intervals[1]->stoppedAt->equalTo(Carbon::parse('2026-05-10T00:00:00Z')))->toBeTrue()
        ->and($intervals[1]->resumedAt)->toBeNull();
});

it('másik bérlő history-ja nem látszik', function () {
    $this->switch->stopNewCharges($this->accountId, 'ok');

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(app(GatewayStopHistory::class)->intervals())->toBe([])
        ->and(DB::table('gateway_account_stops')->count())->toBe(0);
});

it('egy NEM TERHELŐ fiók leállása nem kerül az intervallumok közé (HUMAN-QUEUE #95, PR #101 review BLOCKING B2)', function () {
    // A telepítés 'stripe'-on keresztül terhel (lásd a beforeEach-et); egy
    // 'simplepay' fiók leállása soha nem érintett egyetlen terhelést sem itt
    // — ugyanaz a predikátum, mint a `DatabasePayments::takesNewCharges()`.
    $otherAccountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $otherAccountId, 'tenant_id' => $this->tenant->id, 'provider' => 'simplepay',
        'external_account_id' => 'acct_other', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha SimplePay', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // KÜLÖNBÖZŐ, ellenőrizhető pillanatokban (PR #101 review, round 2 NIT):
    // ne a beszúrás sorrendje vagy a darabszám bizonyítsa a szűrést, hanem a
    // visszaadott intervallum SAJÁT `stoppedAt`-ja — a simplepay-é máskor
    // állt le, mint a stripe-é, tehát ha a szűrő rosszul szűrne (vagy
    // egyáltalán nem szűrne), ez az állítás a simplepay pillanatát látná.
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:00:00Z'));
    $this->switch->stopNewCharges($otherAccountId, 'simplepay karbantartás');

    Carbon::setTestNow(Carbon::parse('2026-05-02T00:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'stripe karbantartás');

    $intervals = $this->history->intervals();

    expect($intervals)->toHaveCount(1)
        ->and($intervals[0]->stoppedAt->equalTo(Carbon::parse('2026-05-02T00:00:00Z')))->toBeTrue();
});

it('két esemény ugyanabban a pillanatban a `seq` szerint rendeződik, nem véletlen azonosító szerint (PR #101 review, SHOULD 3)', function () {
    $frozen = Carbon::parse('2026-05-01T00:00:00Z');
    Carbon::setTestNow($frozen);

    // Leállítás és visszaengedés UGYANABBAN a fagyasztott pillanatban — pont
    // az eset, amiben `occurred_at` egyedül nem dönt a két esemény sorrendjéről,
    // és egy véletlen `id` szerinti rendezés a `stopped`-et a `resumed` UTÁN is
    // sorolhatná, amivel a visszaengedés egy SOHA meg nem nyílt intervallumot
    // zárna le.
    $this->switch->stopNewCharges($this->accountId, 'leáll');
    $this->switch->resumeNewCharges($this->accountId, 'visszaengedve');

    $rows = DB::table('gateway_account_stops')->orderBy('occurred_at')->orderBy('seq')->get();

    expect($rows)->toHaveCount(2)
        ->and((string) $rows[0]->occurred_at)->toBe((string) $rows[1]->occurred_at)
        ->and((int) $rows[0]->seq)->toBeLessThan((int) $rows[1]->seq)
        ->and($rows[0]->event)->toBe('stopped')
        ->and($rows[1]->event)->toBe('resumed');

    // Egy LEZÁRT (nem nyitott) intervallum — a `seq` rendezése nélkül ez a
    // pár fordítva is párosodhatna.
    $intervals = $this->history->intervals();

    expect($intervals)->toHaveCount(1)
        ->and($intervals[0]->resumedAt)->not->toBeNull();
});

it('a gateway-fiók ÖNMAGÁBAN, a bérlő nélkül törölve továbbra is visszautasítva — a history védi (PR #101 review, round 2 SHOULD 1)', function () {
    $this->switch->stopNewCharges($this->accountId, 'ok');

    // Egyetlen állítás, nem kettő: a sértett FK a tranzakciót megbukottra
    // állítja, és utána ugyanabban a tranzakcióban semmilyen újabb
    // lekérdezés nem fut le (25P02) — pontosan ahogy a testvér
    // `GatewayAccountTest`-ben is egy állítás méri az ismeretlen
    // szolgáltatót elutasító kényszert.
    expect(fn () => DB::table('gateway_accounts')->where('id', $this->accountId)->delete())
        ->toThrow(QueryException::class, 'gateway_account_stops_account_fk');
});
