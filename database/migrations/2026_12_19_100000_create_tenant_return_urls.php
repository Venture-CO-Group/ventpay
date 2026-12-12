<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant's allowed return origins (Connect V5a; ADR 0012 4. and 7.; V4a
 * security review S2; the unconditional prerequisite of HUMAN-QUEUE #151).
 * A hosted page — the provider's checkout, the onboarding page — sends the
 * browser back only to an address whose origin is on this list.
 *
 * One list per world: a live payment never returns to a staging origin. An
 * empty list allows nothing, in either world.
 *
 * Origins only — scheme, host, port, in the one canonical form
 * `ReturnOrigin` writes. The checks below repeat its shape so that a row the
 * application did not write cannot widen the list: no path, no user info, no
 * wildcard, no plain http.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_return_urls', function (Blueprint $table): void {
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('origin', 300);
            $table->timestampTz('created_at');

            $table->primary(['tenant_id', 'livemode', 'origin']);
        });

        DB::statement("alter table tenant_return_urls add constraint tenant_return_urls_origin_check check (
            origin ~ '^[a-z][a-z0-9+.-]{1,62}://[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?(?::[0-9]{1,5})?\$'
            and origin !~ '^(http|javascript|vbscript|data|file|blob|about|ftp|ws|wss|intent|content|chrome|view-source|mailto|tel|sms|jar|ldap|ssh)://'
            and origin !~ '\\.\\.'
            and (origin like 'https://%' or split_part(origin, '://', 1) like '%.%')
            and origin !~ '^(x-safari-|googlechrome|firefox|microsoft-edge|opera|itms)')");

        TenantPolicy::apply('tenant_return_urls', ['select', 'insert', 'delete']);
        ModePolicy::apply('tenant_return_urls');
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_return_urls');
    }
};
