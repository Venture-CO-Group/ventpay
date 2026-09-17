<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * A reporting-kérés alatt a kapcsolatnak nincs hozzárendelt tranzakció-azonosítója.
 *
 * Ezen egy DOKUMENTÁLT garancia áll. A `Journal::page()` kontraktusa kimondja,
 * hogy egy tranzakción belül kapott kurzor nem élheti túl a tranzakciót —
 * mert a saját írásait a horizont elszámoltnak veszi, és egy visszagörgetés
 * után a kurzor olyan tételek fölött állna, amik léteznek. A HTTP-út ezt ma
 * nem éri el: egy olvasó tranzakcióhoz a Postgres nem rendel xid-t.
 *
 * „Ma nem éri el" viszont egy tulajdonság, nem egy tény — pontosan az a fajta,
 * ami akkor szűnik meg csendben, amikor valaki a kérést tranzakcióba burkolja
 * (egy middleware, egy „legyen atomi" ötlet). Ez a teszt akkor pirosodik,
 * amikor a dokumentált garancia megszűnik, nem azután.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create([
        'slug' => 'noxid-'.Str::random(6),
        'name' => 'NoXid Kft.',
        'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id);

    ServiceClient::create([
        'client_id' => 'ventos',
        'name' => 'ventOS',
        'scopes' => ['reporting.read'],
    ]);

    $this->context->forget();
});

afterEach(function () {
    $this->clearCommittedData();
});

it('a reporting-kérés alatt nincs hozzárendelt tranzakció-azonosító', function () {
    $assigned = [];

    // A kérés KÖZBEN mérünk, nem utána: egy middleware nyitotta tranzakció a
    // válasz idejére már lezárulna.
    app()->afterResolving(
        RevenueReport::class,
        function () use (&$assigned): void {
            $assigned[] = DB::selectOne('select pg_current_xact_id_if_assigned() as id')->id;
        }
    );

    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'ventos',
        'tenant_id' => $this->tenant->id,
        'scope' => 'reporting.read',
    ]));

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/reporting/revenue')
        ->assertOk();

    expect($assigned)->not->toBeEmpty('A riport nem oldódott fel — a mérés nem futott le.');
    expect($assigned)->each->toBeNull();
});
