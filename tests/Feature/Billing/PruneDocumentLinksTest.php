<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/**
 * A dead document link (expired or revoked) has an end: 30 days after it died
 * the row goes. (The route index keeps only a hash, a kind and two ids — no
 * personal data, and no policy lets anyone delete from it; a pruned link's
 * route resolves to nothing, so the page is a 404.) The command
 * runs on the owner connection, which the open test transaction would hide
 * rows from — hence the non-transactional schema.
 */
uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-01T09:00:00Z'));
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
});

afterEach(fn () => Carbon::setTestNow());

function dlp_link(string $tenantId, string $reference, ?Carbon $expires, ?Carbon $revoked): string
{
    $id = (string) Str::uuid();

    app(TenantContext::class)->runFor($tenantId, function () use ($tenantId, $id, $expires, $revoked) {
        $document = test()->createFinalizableDocument($tenantId, 12_700, 2_700, 'HUF');
        $customer = (string) DB::table('billing_documents')->where('id', $document)->value('customer_id');
        $hash = hash('sha256', $id);

        DB::table('document_links')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'livemode' => false, 'billing_document_id' => $document,
            'customer_id' => $customer, 'token_hash' => $hash, 'origin' => 'admin',
            'expires_at' => $expires ?? now()->addDays(90), 'revoked_at' => $revoked,
            'revoke_reason' => $revoked === null ? null : 'superseded',
            'created_at' => now()->subDays(200), 'updated_at' => now(),
        ]);
    }, Mode::Test);

    return $id;
}

function dlp_ids(string $tenantId): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('document_links')->pluck('id')->all(), Mode::Test);
}

it('az alkalmazás-szerepkör nem törölhet linket (append-only jog nélkül marad a tulajdonosi parancs)', function () {
    expect(DB::selectOne('select has_table_privilege(current_user, ?, ?) as granted', ['document_links', 'delete'])->granted)->toBeFalse();
});

it('a lejárat vagy visszavonás után 30 napnál régebbit törli, az élőt és a frisset nem; a próbafutás semmit', function () {
    $expiredLong = dlp_link($this->tenant->id, 'a', now()->subDays(31), null);
    $revokedLong = dlp_link($this->tenant->id, 'b', now()->addDays(10), now()->subDays(31));
    $expiredRecent = dlp_link($this->tenant->id, 'c', now()->subDays(5), null);
    $revokedRecent = dlp_link($this->tenant->id, 'd', now()->addDays(10), now()->subDays(5));
    $live = dlp_link($this->tenant->id, 'e', null, null);
    $otherTenant = dlp_link($this->other->id, 'f', now()->subDays(60), null);

    $this->artisan('ventpay:prune-document-links', ['--dry-run' => true])->assertSuccessful();
    expect(dlp_ids($this->tenant->id))->toHaveCount(5);

    $this->artisan('ventpay:prune-document-links')->assertSuccessful();

    expect(dlp_ids($this->tenant->id))->toEqualCanonicalizing([$expiredRecent, $revokedRecent, $live])
        ->and(dlp_ids($this->other->id))->toBe([]);
});
