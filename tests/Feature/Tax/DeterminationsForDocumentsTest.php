<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * M7.10: the VAT analytics ask for the determinations of a whole period's
 * documents at once, and read the place of supply with them.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'det', 'name' => 'Det', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

it('egy lekérdezéssel adja vissza a bizonylatok határozatát, a teljesítés helyével', function () {
    $domestic = $this->createBillingDocument($this->tenant->id, 'HUF', withTaxDetermination: true);
    $plain = $this->createBillingDocument($this->tenant->id, 'HUF');

    $found = app(TaxDeterminations::class)->forDocuments([$domestic, $plain, 'not-a-uuid']);

    expect(array_keys($found))->toBe([$domestic])
        ->and($found[$domestic]->treatment)->toBe(TaxTreatment::Domestic)
        ->and($found[$domestic]->rateBps)->toBe(2_700)
        ->and($found[$domestic]->placeOfSupply)->toBe('HU');
});

it('üres listára üres választ ad, lekérdezés nélkül', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(app(TaxDeterminations::class)->forDocuments([]))->toBe([])
        ->and(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();
});

it('a régi, egy bizonylatos olvasás is ugyanazt a teljesítés-helyet adja', function () {
    $document = $this->createBillingDocument($this->tenant->id, 'HUF', withTaxDetermination: true);

    expect(app(TaxDeterminations::class)->forDocument($document)?->placeOfSupply)->toBe('HU');
});
