<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The shared home for a free-text reason an administrator typed
 * (HUMAN-QUEUE #72, #95 c) — `AuditLog` keeps only the id `store()` hands
 * back, never the text.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'reasons-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->reasons = app(Reasons::class);
});

it('tárolja a szöveget, és a visszaadott hivatkozással olvasható vissza', function () {
    $subjectId = (string) Str::uuid();
    $id = $this->reasons->store('dunning_process', $subjectId, 'dunning.rescheduled', 'Az ügyfél telefonált.');

    expect($id)->toBeString()
        ->and($this->reasons->find($id))->toBe('Az ügyfél telefonált.');
});

it('a sor a bérlőjéhez kötött, a tenant_id a kötött kontextusból jön, nem a hívótól', function () {
    $subjectId = (string) Str::uuid();
    $id = $this->reasons->store('dunning_process', $subjectId, 'dunning.rescheduled', 'Valami.');

    expect(DB::table('reasons')->where('id', $id)->value('tenant_id'))->toBe($this->tenant->id);
});

it('ismeretlen vagy nem-uuid hivatkozásra null, nem kivétel', function () {
    expect($this->reasons->find((string) Str::uuid()))->toBeNull()
        ->and($this->reasons->find('nem-uuid'))->toBeNull();
});

it('idegen bérlő sora nem olvasható — a sor-szintű biztonság szűri', function () {
    $subjectId = (string) Str::uuid();
    $id = $this->reasons->store('dunning_process', $subjectId, 'dunning.rescheduled', 'Csak az enyém.');

    $other = Tenant::create(['slug' => 'reasons-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);

    expect($this->reasons->find($id))->toBeNull();
});

it('a `text` oszlop nem kerül az audit mellé — csak a hívó dönti el, mi megy az auditba', function () {
    // This contract only stores and finds; it never writes to `audit_logs`
    // itself — the three real call sites (dunning, gateway, invoicer) are
    // what prove the audit side stays `reason_ref`-only.
    $subjectId = (string) Str::uuid();
    $id = $this->reasons->store('gateway_account', $subjectId, 'gateway_account.new_charges_stopped', 'Karbantartás.');

    expect(DB::table('audit_logs')->count())->toBe(0)
        ->and(DB::table('reasons')->where('id', $id)->value('text'))->toBe('Karbantartás.');
});
