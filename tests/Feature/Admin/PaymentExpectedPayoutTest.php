<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\ExpectedPayouts;
use App\Modules\Payments\Domain\Gateway\ExpectedPayout;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * M7.12: a money rail `paid out` lépése a várható dátummal — az admin UI-n,
 * és csak ott (`/v1` nem változik). A dátumot a backend formázza; a lépés
 * `at` mezője üres marad, mert a payout-motor (v2) híján tényleges
 * időbélyeg nincs, és kitalálni nem szabad.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'pay-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->session = [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->payment = function (string $state = 'succeeded'): string {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();

        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'customer_id' => $customerId, 'state' => $state, 'amount_minor' => 16_510, 'currency' => 'HUF',
            'gateway_reference' => 'pi_payout_probe',
            'failure_code' => $state === 'failed' ? 'declined' : null,
            'settled_at' => $state === 'succeeded' ? '2026-12-14 10:00:00' : null,
            'created_at' => '2026-12-14 09:59:00', 'updated_at' => '2026-12-14 10:00:00',
        ]);

        return $id;
    };

    $this->reads = [];
    $this->readerAnswers = function (?string $date): void {
        app()->instance(ExpectedPayouts::class, new class($date, $this) implements ExpectedPayouts
        {
            public function __construct(private ?string $date, private object $test) {}

            public function forPayment(PaymentRef $payment): ?ExpectedPayout
            {
                $this->test->reads[] = $payment->id;

                return $this->date === null ? null : new ExpectedPayout(Carbon::parse($this->date, 'UTC'));
            }
        });
    };
});

it('képességgel rendelkező adapternél a rail a settled után egy várható payout-lépést mutat, formázott dátummal', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)('2026-12-23');

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->assertOk()->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->toBe(['created', 'succeeded', 'paid_out'])
        ->and($rail[1]['at'])->toBe('2026-12-14T10:00:00+00:00')
        ->and($rail[2]['state'])->toBe('pending')
        ->and($rail[2]['at'])->toBeNull()
        ->and($rail[2]['expectedOn'])->toBe('December 23, 2026');
});

it('a dátum a kérés nyelvén formázódik, a böngésző nem számol', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)('2026-12-23');

    $rail = $this->withSession($this->session)->withHeader('Accept-Language', 'hu')
        ->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect($rail[2]['expectedOn'])->toBe('2026. december 23.');
});

it('a többi lépésnek nincs expectedOn mezője értékkel', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)('2026-12-23');

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect($rail[0]['expectedOn'])->toBeNull()->and($rail[1]['expectedOn'])->toBeNull();
});

it('múltbeli várható nap nem jelenik meg (gyorsítótárból maradt dátum sem)', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)('2026-06-20');

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->toBe(['created', 'succeeded']);
});

it('a mai nap még megjelenik', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)('2026-12-20');

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->toBe(['created', 'succeeded', 'paid_out']);
});

it('képesség nélküli adapternél a mező rejtett: nincs paid_out lépés, nem becsült', function () {
    $id = ($this->payment)();
    ($this->readerAnswers)(null);

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->toBe(['created', 'succeeded']);
});

it('az alapértelmezett (null) driveren nincs paid_out lépés', function () {
    $id = ($this->payment)();

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->not->toContain('paid_out');
});

it('sikertelen fizetésnél nem is kérdezi az olvasót', function () {
    $id = ($this->payment)('failed');
    ($this->readerAnswers)('2026-12-23');

    $rail = $this->withSession($this->session)->get('/admin/payments/'.$id)->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->not->toContain('paid_out')
        ->and($this->reads)->toBe([]);
});

it('mindkét szótár megnevezi az új lépést és a dátum-mondatot', function (string $locale) {
    $source = (string) file_get_contents(base_path("resources/js/admin/i18n/{$locale}.ts"));

    expect($source)->toContain('paid_out:')->and($source)->toContain('expectedOn:');
})->with(['en', 'hu']);
