<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Application\GenerateCurrencyStatement;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.11 on the "Riportok" screen: the per-currency statements arrive formatted
 * by the server (the page adds nothing up), the file request is a POST with an
 * Idempotency-Key, `finance` and above, and the download is M7.10's signed,
 * owner-bound link.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-08-10T10:00:00Z'));
    Storage::fake('local');
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'cs-screen', 'name' => 'CS Screen', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $subject = 'sso-anna', string $role = 'finance'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($subject, roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => 'test',
    ];

    $this->post = function (array $body, ?array $session = null, ?string $key = null) {
        $this->flushHeaders();

        return $this->withSession($session ?? ($this->sessionAs)())
            ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
            ->postJson('/admin/reports/statements', $body);
    };

    Queue::fake();
    $this->postAccountingFixture($this->accountingFixture('currency-statement-01.json'), $this->tenant->id);
});

afterEach(fn () => Carbon::setTestNow());

it('a képernyő devizánként, formázva kapja a kimutatást, és nincs nyers minor szám benne', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->assertOk()->viewData('page')['props'];

    expect($props['statements'])->toHaveCount(2)
        ->and(array_column($props['statements'], 'currency'))->toBe(['EUR', 'HUF'])
        ->and($props['statements'][0]['lines'][0])->toHaveKeys(['account', 'name', 'opening', 'debits', 'credits', 'closing'])
        ->and($props['statements'][0]['balances'])->toBeTrue()
        ->and($props['statementFormats'])->toBe(['csv', 'pdf'])
        ->and($props['provisional'])->toBeTrue();

    expect(json_encode($props['statements'], JSON_THROW_ON_ERROR))->not->toMatch('/"(opening|debits|credits|closing)":-?\d/');
});

it('a kimutatás-kérés 202, sorba áll a riport soron, és kulcs nélkül nem megy', function () {
    $answer = ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'pdf'])->assertStatus(202)->json();

    Queue::assertPushed(GenerateCurrencyStatement::class, fn (GenerateCurrencyStatement $job): bool => $job->queue !== 'payments');

    expect($answer['status'])->toBe('queued')->and($answer['poll'])->toContain('/admin/reports/exports/');

    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'pdf'], null, '')->assertStatus(400);
});

it('ugyanaz a kérés más kulccsal is ugyanazt a sort adja, és csak egyszer áll sorba', function () {
    $a = ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->assertStatus(202)->json('id');
    $b = ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->assertStatus(202)->json('id');

    expect($b)->toBe($a)->and(DB::table('report_exports')->count())->toBe(1);
    Queue::assertPushed(GenerateCurrencyStatement::class, 1);
});

it('ismeretlen deviza, formátum vagy időszak 422, és az XLSX nem kimutatás-formátum', function (array $body) {
    ($this->post)($body)->assertStatus(422);

    expect(DB::table('report_exports')->count())->toBe(0);
})->with([
    'unknown currency' => [['period' => '2026-05', 'currency' => 'ZZZ', 'format' => 'csv']],
    'lowercase currency' => [['period' => '2026-05', 'currency' => 'eur', 'format' => 'csv']],
    'xlsx' => [['period' => '2026-05', 'currency' => 'EUR', 'format' => 'xlsx']],
    'bad period' => [['period' => '2026-13', 'currency' => 'EUR', 'format' => 'csv']],
    'no currency' => [['period' => '2026-05', 'format' => 'csv']],
]);

it('readonly és support nem kérheti', function () {
    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'], ($this->sessionAs)('sso-pista', 'readonly'))->assertForbidden();
    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'], ($this->sessionAs)('sso-pista', 'support'))->assertForbidden();
});

it('a kész kimutatás az M7.10 aláírt, igénylőhöz kötött linkjén tölthető le, deviza-nevű fájlként', function () {
    $id = ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->json('id');

    app()->call([new GenerateCurrencyStatement($id, $this->tenant->id, Mode::Test), 'handle']);

    $status = $this->withSession(($this->sessionAs)())->getJson("/admin/reports/exports/{$id}")->assertOk()->json();
    $file = $this->withSession(($this->sessionAs)())->get($status['download'])->assertOk();

    expect($status['status'])->toBe('ready')
        ->and($file->headers->get('Content-Disposition'))->toContain('currency-statement-EUR-2026-05.csv')
        ->and($file->streamedContent())->toContain('227.00')
        ->and(json_encode(DB::table('audit_logs')->where('action', 'report_export.downloaded')->value('changes'), JSON_THROW_ON_ERROR))->toContain('EUR');

    $this->withSession(($this->sessionAs)('sso-bela'))->get($status['download'])->assertNotFound();
});

it('a képernyő a saját legutóbbi kimutatás-fájljait külön listán mutatja', function () {
    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->assertStatus(202);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->viewData('page')['props'];

    expect($props['statementExports'])->toHaveCount(1)
        ->and($props['statementExports'][0])->toMatchArray(['currency' => 'EUR', 'period' => '2026-05', 'format' => 'csv', 'status' => 'queued'])
        ->and($props['exports'])->toBe([]);
});

it('ha a sorba állítás nem sikerül, 503 és elbukott sor, nem 500 és halott sor', function () {
    $original = app(Dispatcher::class);
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('redis is down'));
    $this->app->instance(Dispatcher::class, $dispatcher);

    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->assertStatus(503)->assertJson(['status' => 'failed']);

    expect(DB::table('report_exports')->value('status'))->toBe('failed');

    $this->app->instance(Dispatcher::class, $original);
    ($this->post)(['period' => '2026-05', 'currency' => 'EUR', 'format' => 'csv'])->assertStatus(202);
});
