<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/**
 * Az előnézet pszeudonim (a hivatkozás és az összeg a `fiscal_documents`-en át
 * ügyfélhez köthető), tehát vége van: 90 nap (biztonsági review, deploy-test-mode).
 * `RebuildsSchemaWithoutTransaction`: a parancs a tulajdonosi kapcsolaton fut,
 * ami a nyitott teszt-tranzakció sorait nem látja.
 */
uses(RebuildsSchemaWithoutTransaction::class);

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
});

function preview_row(string $tenantId, string $reference, int $daysOld): void
{
    app(TenantContext::class)->runFor($tenantId, fn () => DB::table('invoice_previews')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'external_id' => 'null_doc_'.substr(md5($reference), 0, 16),
        'null_label' => 'NULL-INV-'.$reference, 'kind' => 'invoice', 'document_reference' => $reference,
        'payload' => '{}', 'created_at' => now()->subDays($daysOld),
    ]), Mode::Test);
}

function preview_refs(string $tenantId): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('invoice_previews')->orderBy('document_reference')->pluck('document_reference')->all(), Mode::Test);
}

it('az alkalmazás-szerepkör nem törölhet előnézetet (append-only)', function () {
    expect(DB::selectOne('select has_table_privilege(current_user, ?, ?) as granted', ['invoice_previews', 'delete'])->granted)->toBeFalse();
});

it('a 90 napnál régebbit minden bérlőnél törli, a frisset nem; a próbafutás semmit', function () {
    preview_row($this->tenant->id, 'old-a', 91);
    preview_row($this->tenant->id, 'new-a', 10);
    preview_row($this->other->id, 'old-b', 120);

    $this->artisan('ventpay:prune-invoice-previews', ['--dry-run' => true])->assertSuccessful();
    expect(preview_refs($this->tenant->id))->toBe(['new-a', 'old-a']);

    $this->artisan('ventpay:prune-invoice-previews')->assertSuccessful();
    expect(preview_refs($this->tenant->id))->toBe(['new-a'])
        ->and(preview_refs($this->other->id))->toBe([]);
});
