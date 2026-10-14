<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Eloquent\WorkspaceMember;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta GmbH', 'timezone' => 'Europe/Vienna']);

    $this->context->bind($this->alpha->id, Mode::Test);
    $this->alphaMember = WorkspaceMember::create([
        'sso_sub' => 'sso-alpha-1',
        'email' => 'anna@alpha.test',
        'name' => 'Anna',
        'roles' => ['admin'],
    ]);

    $this->context->bind($this->beta->id, Mode::Test);
    $this->betaMember = WorkspaceMember::create([
        'sso_sub' => 'sso-beta-1',
        'email' => 'bertold@beta.test',
        'name' => 'Bertold',
        'roles' => ['finance'],
    ]);

    $this->context->forget();
});

it('a tenant nem látja a másik tenant sorát Eloquenten', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    expect(WorkspaceMember::query()->pluck('email')->all())->toBe(['anna@alpha.test']);
});

it('nyers SQL-lel sem látja — az RLS a határ, nem a query builder', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $rows = DB::select('select email from workspace_members');

    expect(array_map(fn (object $r): string => (string) $r->email, $rows))->toBe(['anna@alpha.test']);
});

it('a másik tenant sorát nem tudja módosítani', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $affected = DB::update('update workspace_members set name = ? where email = ?', ['Elrontva', 'anna@alpha.test']);

    expect($affected)->toBe(0);

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(WorkspaceMember::query()->where('email', 'anna@alpha.test')->value('name'))->toBe('Anna');
});

it('a másik tenant sorát nem tudja törölni', function () {
    $this->context->bind($this->beta->id, Mode::Test);

    $deleted = DB::delete('delete from workspace_members where email = ?', ['anna@alpha.test']);

    expect($deleted)->toBe(0);

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(WorkspaceMember::query()->count())->toBe(1);
});

it('idegen tenant_id-vel nem lehet sort beszúrni', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    expect(fn () => DB::insert(
        'insert into workspace_members (id, tenant_id, sso_sub, email, created_at, updated_at)
         values (gen_random_uuid(), ?, ?, ?, now(), now())',
        [$this->beta->id, 'sso-smuggled', 'smuggled@beta.test']
    ))->toThrow(QueryException::class);
});

it('tenant kötés nélkül a lekérdezés kivételt dob, nem üres halmazt ad', function () {
    expect(fn () => WorkspaceMember::query()->get())->toThrow(TenantContextMissing::class);
});

it('tenant kötés nélkül a nyers lekérdezés sem ad vissza sort', function () {
    // Az alkalmazás kivételt dob, a DB pedig semmit nem ad vissza — két
    // egymástól független zár ugyanazon a határon.
    expect(DB::select('select email from workspace_members'))->toBe([]);
});

it('tenant kötés nélkül az írás is kivétel', function () {
    expect(fn () => WorkspaceMember::create([
        'sso_sub' => 'sso-nowhere',
        'email' => 'nowhere@example.test',
    ]))->toThrow(TenantContextMissing::class);
});

it('idegen tenant erőforrása 404, nem 403', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    expect(fn () => WorkspaceMember::query()->findOrFail($this->betaMember->id))
        ->toThrow(ModelNotFoundException::class);
});

it('a runFor visszaállítja az előző tenantot', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $email = $this->context->runFor(
        $this->beta->id,
        fn (): string => (string) WorkspaceMember::query()->value('email'), Mode::Test
    );

    expect($email)->toBe('bertold@beta.test')
        ->and($this->context->id())->toBe($this->alpha->id);
});

it('a runFor kivétel esetén is visszaállítja az előző tenantot', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    try {
        $this->context->runFor($this->beta->id, function (): void {
            throw new RuntimeException('elszállt');
        }, Mode::Test);
    } catch (RuntimeException) {
        // szándékos
    }

    expect($this->context->id())->toBe($this->alpha->id);
});

it('a tenant_id-t a kontextus adja, nem a hívó', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $member = WorkspaceMember::create([
        'tenant_id' => $this->beta->id,
        'sso_sub' => 'sso-alpha-2',
        'email' => 'csaba@alpha.test',
    ]);

    expect($member->tenant_id)->toBe($this->alpha->id);
});

it('a tenants tábla minden tenantot lát — nem tenant-scoped', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    expect(Tenant::query()->count())->toBe(2);
});

it('a nem UUID tenant azonosítót nem köti be', function (string $value) {
    expect(fn () => $this->context->bind($value, Mode::Test))->toThrow(InvalidArgumentException::class);
})->with([
    'word' => 'not-a-uuid',
    'sql' => "' or 1=1 --",
    'empty' => '',
    'truncated uuid' => '01a08cc7-db6e-71ff-8f8a',
]);

it('a jobok között elengedi a tenantot', function () {
    // Egy worker túléli a jobot, amit futtat. Kötés után a következő job — ha
    // elfelejt kötni — az előző tenantjaként olvasna és írna, hiba nélkül.
    $this->context->bind($this->alpha->id, Mode::Test);

    event(new JobProcessed('redis', new class extends Job implements Illuminate\Contracts\Queue\Job
    {
        public function __construct()
        {
            $this->connectionName = 'redis';
        }

        public function getJobId(): string
        {
            return 'probe';
        }

        public function getRawBody(): string
        {
            return '{}';
        }

        public function attempts(): int
        {
            return 1;
        }
    }));

    expect($this->context->has())->toBeFalse();
});

it('szinkron sorban lefutott jobon NEM oldja fel a hívó tenant-kötését', function () {
    // QUEUE_CONNECTION=sync (phpunit.xml): a dispatch() itt AZONNAL lefut,
    // ugyanabban a hívásban, ami elindította — nem egy worker következő
    // körében. A JobProcessed esemény ettől függetlenül kilövődik (a sync
    // driver is felemeli), tehát az számít, hogy a JOB PÉLDÁNYA SyncJob-e,
    // nem az, hogy az esemény megvolt-e vagy hogy melyik néven fut a
    // kapcsolat. A fenti teszt a 'redis' ágat méri; ez a sync ágat — a
    // `VentMailMailer::send()` szinkron dispatch-a pont ezt az esetet
    // futtatta bele a hívó tenant-kötésének elvesztésébe, mielőtt ezt
    // javítottuk.
    $this->context->bind($this->alpha->id, Mode::Test);

    TenantIsolationTest_TrivialSyncJob::dispatch();

    expect($this->context->has())->toBeTrue()
        ->and($this->context->id())->toBe($this->alpha->id);
});

it('bármilyen névre eső, de SyncJob példányú feldolgozás sem oldja fel a kötést — a "deferred" driver esete', function () {
    // A `deferred` driver a SyncQueue-t örökli, változtatás nélküli
    // resolveJob()-bal — ugyanaz a SyncJob példány, más kapcsolat-név.
    // Egy névlistára néző ellenőrzés ezt csak akkor fogná meg, ha valaki
    // kézzel felveszi rá — a példány-ellenőrzés nem szorul erre.
    $this->context->bind($this->alpha->id, Mode::Test);

    $job = new SyncJob(app(), '{}', 'deferred', 'default');

    event(new JobProcessed('deferred', $job));

    expect($this->context->has())->toBeTrue()
        ->and($this->context->id())->toBe($this->alpha->id);
});

it('a bérlő-azonosítót KANONIZÁLJA, mert egy UUID-nak több helyesírása van', function () {
    // A `Str::isUuid` kis- és nagybetűset egyaránt elfogad, és a Postgres az
    // `uuid` OSZLOPOKNÁL kanonizál — tehát a policy-knek a két helyesírás
    // ugyanaz a bérlő. Semminek, ami az azonosítót SZÖVEGKÉNT kezeli, nem az:
    // a fogyasztás-referencia digestje pontosan ezt teszi, és egy nagybetűs
    // azonosító ott második identitást adott ugyanannak a batch-nek — mérve,
    // két sor, kétszáz egység egyetlen jelentésre.
    //
    // Egy helyen, itt, hogy egyetlen alattunk lévő rétegnek se kelljen tudnia
    // róla. A `ReferenceDigest` szándékosan NEM kanonizál: ő azt írja alá, amit
    // kap, és a KAT vektorai emiatt maradnak igazak.
    $tenant = Tenant::create(['slug' => 'nagybetus', 'name' => 'Nagybetűs', 'timezone' => 'UTC']);

    $this->context->bind(strtoupper($tenant->id), Mode::Test);

    expect($this->context->id())->toBe(strtolower($tenant->id));

    // És az adatbázis-munkamenet is a kanonikus alakot kapta.
    expect((string) DB::scalar('select current_setting(?, true)', [(string) config('ventpay.tenancy.session_variable')]))
        ->toBe(strtolower($tenant->id));
});

/**
 * A job, aminek nincs dolga — csak a sync kapcsolat JobProcessed eseményét
 * kell kiváltania, valós munka nélkül.
 */
final class TenantIsolationTest_TrivialSyncJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
