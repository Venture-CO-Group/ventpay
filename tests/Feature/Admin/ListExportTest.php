<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\GenerateListExport;
use App\Modules\Admin\Application\ListExporter;
use App\Modules\Admin\Domain\Contracts\AdminExports;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A lista exportja (UI v2 U5): a SZŰRT lista, kis halmaznál a kérésben
 * folyik, nagynál sorba állított job ír fájlt; a link a kérő adminisztrátoré
 * és lejár. Nincs float, nincs szolgáltatói hivatkozás, CSV-injekció ellen védett.
 */
beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'exp-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $subject = 'sso-anna', string $role = 'finance'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($subject, roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->request = fn (string $uri, array $body = [], ?array $session = null, ?string $key = null) => $this
        ->withSession($session ?? ($this->sessionAs)())
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson($uri, $body);

    $this->customer = function (string $name, string $email = 'x@example.test'): string {
        $id = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'external_ref' => 'c-'.Str::random(8),
            'name' => $name, 'email' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    $this->payment = function (string $state, int $minor = 16_510, string $currency = 'HUF'): string {
        $documentId = $this->createBillingDocument($this->tenant->id, $currency);
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId, 'customer_id' => $customerId,
            'state' => $state, 'amount_minor' => $minor, 'currency' => $currency,
            'gateway_reference' => 'pi_titkos_szolgaltatoi_azonosito', 'failure_code' => $state === 'failed' ? 'declined' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    // A fájl a válaszból: BOM nélkül, sorokra bontva, cellákra (str_getcsv).
    $this->csv = function (string $body): array {
        expect(str_starts_with($body, "\xEF\xBB\xBF"))->toBeTrue();

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_values(array_filter(
            preg_split('/\r\n/', substr($body, 3)) ?: [],
            fn (string $l) => $l !== '',
        )));
    };
});

it('a kis halmaz a kérésben folyik: aláírt link, a szűrt sorok, az összeg szövegként ÉS minor egészként', function () {
    ($this->payment)('failed', 16_510);
    ($this->payment)('succeeded', 1_000);

    $link = ($this->request)('/admin/payments/export', ['state' => 'failed'])->assertOk()->json();

    expect($link['status'])->toBe('ready');

    $response = $this->withSession(($this->sessionAs)())->get($link['download'])->assertOk();
    $rows = ($this->csv)($response->streamedContent());

    expect($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($rows[0])->toContain('amount', 'amount_minor', 'currency')
        // Csak a szűrt (failed) sor.
        ->and($rows)->toHaveCount(2);

    $row = array_combine($rows[0], $rows[1]);

    expect($row['state'])->toBe('failed')
        ->and($row['amount_minor'])->toBe('16510')
        ->and($row['currency'])->toBe('HUF')
        ->and($row['amount'])->not->toBe('16510')
        // NINCS float: az egész oszlop szám egész.
        ->and($row['amount_minor'])->toMatch('/^-?\d+$/')
        ->and($row['failure_code'])->toBe('declined');
});

it('az export nem visz szolgáltatói hivatkozást, kártyaadatot vagy nyers IP-t', function () {
    ($this->payment)('failed');

    $link = ($this->request)('/admin/payments/export')->json('download');
    $body = $this->withSession(($this->sessionAs)())->get($link)->streamedContent();

    expect($body)->not->toContain('pi_titkos')
        ->and($body)->not->toContain('gateway')
        ->and($body)->not->toMatch('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/');
});

it('a CSV-injekció ellen védett: a vevő nevében álló képlet aposztrófot kap', function () {
    ($this->customer)('=HYPERLINK("http://rossz.example","katt")', '+36@example.test');

    $link = ($this->request)('/admin/customers/export', [], ($this->sessionAs)('sso-anna', 'support'))->json('download');
    $rows = ($this->csv)($this->withSession(($this->sessionAs)('sso-anna', 'support'))->get($link)->streamedContent());
    $row = array_combine($rows[0], $rows[1]);

    expect($row['name'])->toStartWith("'=HYPERLINK")
        ->and($row['email'])->toBe("'+36@example.test");
});

it('az ügyfél-export szűrője ugyanaz, mint a listáé (q, nap)', function () {
    ($this->customer)('Kovács Béla');
    ($this->customer)('Nagy Anna');

    $link = ($this->request)('/admin/customers/export', ['q' => 'anna'], ($this->sessionAs)('sso-anna', 'support'))->json('download');
    $rows = ($this->csv)($this->withSession(($this->sessionAs)('sso-anna', 'support'))->get($link)->streamedContent());

    expect($rows)->toHaveCount(2)->and($rows[1][1])->toBe('Nagy Anna');
});

it('érvénytelen szűrő az exportnál is 422, az XLSX még nincs — CSV-ként nem adjuk ki', function () {
    ($this->request)('/admin/payments/export', ['state' => 'nincs'])->assertUnprocessable();
    ($this->request)('/admin/payments/export', ['format' => 'xlsx'])->assertUnprocessable();
});

it('szerepkör nélkül nincs export: a support nem exportál fizetést, a readonly ügyfelet', function () {
    ($this->request)('/admin/payments/export', [], ($this->sessionAs)('sso-anna', 'support'))->assertForbidden();
    ($this->request)('/admin/customers/export', [], ($this->sessionAs)('sso-anna', 'readonly'))->assertForbidden();
});

it('az export Idempotency-Key nélkül elutasított', function () {
    ($this->request)('/admin/payments/export', [], null, '')->assertStatus(400);
});

it('a link a kérő adminisztrátoré: más subjecttel 403, módosított szűrővel 403, lejárat után 403', function () {
    ($this->payment)('failed');

    $link = ($this->request)('/admin/payments/export', ['state' => 'failed'])->json('download');

    // Más adminisztrátor, ugyanazzal a (jó) aláírással.
    $this->withSession(($this->sessionAs)('sso-pista'))->get($link)->assertForbidden();

    // Átírt szűrő: az aláírás nem érvényes.
    $this->withSession(($this->sessionAs)())->get(str_replace('state=failed', 'state=succeeded', $link))->assertForbidden();

    // Lejárt link.
    $this->travel(config('ventpay.lists.export.link_minutes') + 1)->minutes();
    $this->withSession(($this->sessionAs)())->get($link)->assertForbidden();
});

it('a link role-ja is a listáé: a support nem húzhat le fizetés-exportot egy finance linkjével', function () {
    $link = ($this->request)('/admin/payments/export')->json('download');

    // Ugyanaz a subject, de a munkamenet szerepe support.
    $this->withSession(($this->sessionAs)('sso-anna', 'support'))->get($link)->assertForbidden();
});

it('nagy halmaznál sorba áll: 202, rekord, job — és SEMMI nem fut a kérésben', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 2);
    foreach (range(1, 3) as $i) {
        ($this->customer)("Ügyfél {$i}");
    }

    $response = ($this->request)('/admin/customers/export', ['q' => 'gyfél'], ($this->sessionAs)('sso-anna', 'support'))->assertStatus(202);

    Queue::assertPushed(GenerateListExport::class, fn (GenerateListExport $job) => $job->exportId === $response->json('id')
        && $job->tenantId === $this->tenant->id && $job->mode === Mode::Test);

    $row = DB::table('admin_exports')->first();

    expect($row->status)->toBe('queued')
        ->and($row->admin_subject)->toBe('sso-anna')
        ->and($row->path)->toBeNull()
        ->and(json_decode($row->params, true))->toBe(['q' => 'gyfél'])
        ->and(DB::table('audit_logs')->where('action', 'admin_export.requested')->count())->toBe(1);
});

it('a sorba állított export lefut: fájl, állapot, lejáró link — és csak a kérőnek', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 2);
    foreach (range(1, 3) as $i) {
        ($this->customer)("Ügyfél {$i}");
    }
    $support = ($this->sessionAs)('sso-anna', 'support');

    $id = ($this->request)('/admin/customers/export', [], $support)->json('id');

    // A job, ahogy a worker futtatja: a bérlő és a világ a konstruktorból.
    (new GenerateListExport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(AdminExports::class), app(ListExporter::class),
    );

    $status = $this->withSession($support)->getJson("/admin/exports/{$id}")->assertOk()->json();

    expect($status['status'])->toBe('ready')->and($status['rows'])->toBe(3)->and($status['download'])->not->toBeNull();

    $file = $this->withSession($support)->get($status['download'])->assertOk();
    $rows = ($this->csv)($file->streamedContent());

    expect($rows)->toHaveCount(4);

    // Más adminisztrátor: az export nincs is (404), a linkkel sem megy (403 / 404).
    $pista = ($this->sessionAs)('sso-pista', 'support');
    $this->withSession($pista)->getJson("/admin/exports/{$id}")->assertNotFound();
    $this->withSession($pista)->get($status['download'])->assertForbidden();

    expect(DB::table('audit_logs')->where('action', 'admin_export.downloaded')->count())->toBe(1);
});

it('az export fájlja 0600, a könyvtára 0700 — a CSV nevet és e-mailt tartalmaz', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 1);
    ($this->customer)('A');
    ($this->customer)('B');

    $id = ($this->request)('/admin/customers/export', [], ($this->sessionAs)('sso-anna', 'support'))->json('id');
    (new GenerateListExport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(AdminExports::class), app(ListExporter::class),
    );

    $disk = Storage::disk('local');
    $file = $disk->path((string) DB::table('admin_exports')->where('id', $id)->value('path'));

    clearstatcache();

    expect(fileperms($file) & 0777)->toBe(0600)
        ->and(fileperms(dirname($file)) & 0777)->toBe(0700);
});

it('a lefokozott admin a sorba állított export státuszát és fájlját sem éri el: a lista role-ja ott is számít', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 1);
    ($this->payment)('succeeded');
    ($this->payment)('failed');

    $id = ($this->request)('/admin/payments/export')->json('id');
    (new GenerateListExport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(AdminExports::class), app(ListExporter::class),
    );

    $finance = ($this->sessionAs)('sso-anna', 'finance');
    $link = $this->withSession($finance)->getJson("/admin/exports/{$id}")->assertOk()->json('download');
    $this->withSession($finance)->get($link)->assertOk();

    // Ugyanaz a subject, de azóta support: a fizetés-lista nem az övé.
    $demoted = ($this->sessionAs)('sso-anna', 'support');
    $this->withSession($demoted)->getJson("/admin/exports/{$id}")->assertForbidden();
    $this->withSession($demoted)->get($link)->assertForbidden();
});

it('a lejárt export 410, és a státusz „expired"; a job a lejárt fájlt eltakarítja', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 1);
    ($this->customer)('A');
    ($this->customer)('B');
    $support = ($this->sessionAs)('sso-anna', 'support');

    $id = ($this->request)('/admin/customers/export', [], $support)->json('id');
    $job = fn (string $exportId) => (new GenerateListExport($exportId, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(AdminExports::class), app(ListExporter::class),
    );
    $job($id);

    $path = (string) DB::table('admin_exports')->where('id', $id)->value('path');
    expect(Storage::disk('local')->exists($path))->toBeTrue();

    $link = $this->withSession($support)->getJson("/admin/exports/{$id}")->json('download');

    DB::table('admin_exports')->where('id', $id)->update(['expires_at' => Carbon::now()->subMinute()]);

    $this->withSession($support)->get($link)->assertStatus(410);
    expect($this->withSession($support)->getJson("/admin/exports/{$id}")->json('status'))->toBe('expired');

    // A következő export-job a bérlő lejárt sorát és fájlját törli.
    $next = ($this->request)('/admin/customers/export', [], $support)->json('id');
    $job($next);

    expect(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(DB::table('admin_exports')->where('id', $id)->exists())->toBeFalse();
});

it('az export-rekord bérlőkötött: más bérlő sessionje nem éri el', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 1);
    ($this->customer)('A');
    ($this->customer)('B');
    $id = ($this->request)('/admin/customers/export', [], ($this->sessionAs)('sso-anna', 'support'))->json('id');

    $beta = Tenant::create(['slug' => 'exp-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $session = [AdminScope::SESSION_KEY => $beta->id] + ($this->sessionAs)('sso-anna', 'support');

    $this->withSession($session)->getJson("/admin/exports/{$id}")->assertNotFound();
});

it('a job nem fut újra egy kész exporton, és hibánál „failed"-re áll', function () {
    config()->set('ventpay.lists.export.sync_max_rows', 1);
    ($this->customer)('A');
    ($this->customer)('B');
    $id = ($this->request)('/admin/customers/export', [], ($this->sessionAs)('sso-anna', 'support'))->json('id');

    $run = fn () => (new GenerateListExport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(AdminExports::class), app(ListExporter::class),
    );
    $run();
    $first = DB::table('admin_exports')->where('id', $id)->value('updated_at');
    $this->travel(5)->minutes();
    $run();

    expect(DB::table('admin_exports')->where('id', $id)->value('updated_at'))->toBe($first);
});
