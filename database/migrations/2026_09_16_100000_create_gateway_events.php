<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The raw events a provider sends us, and what we made of them (spec 12.5).
 *
 * Two tables, because `.claude/rules/database.md` puts `gateway_events` among
 * the append-only ones and means it: the payload's whole value is that it is
 * the provider's verbatim message, and a table that also carries `attempts`
 * and `last_error` needs an UPDATE grant, which is the grant that would let
 * the payload be rewritten. So the message is immutable and the work state
 * lives beside it.
 *
 * **Neither is tenant-scoped, and that is deliberate.** A webhook arrives
 * unauthenticated and says nothing about which tenant it concerns — with one
 * shared provider account (HUMAN-QUEUE #22) the account cannot say either. The
 * tenant is worked out afterwards, from the object the event names. A nullable
 * `tenant_id` under row level security would make exactly the unresolved rows
 * invisible to everybody, including the processor whose job is to resolve
 * them, because FORCE RLS binds the owner too. `resolved_tenant_id` is
 * therefore a finding, not an owner — the name says so.
 *
 * `.claude/rules/database.md` names `(gateway_account_id, external_event_id)`
 * as the unique key. With one account per deployment the provider's event id
 * is already unique and the account column would be a constant; the unique is
 * on `(provider, external_event_id)` and the rule's intent — one row per
 * provider event — is kept. HUMAN-QUEUE #27 records the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider', 32);
            $table->string('external_event_id', 255);
            $table->string('type', 255);
            // The body as it arrived, minus what nobody is allowed to keep —
            // see App\Modules\Webhooks\Domain\PayloadRedaction for which
            // fields those are and why the prohibitions win over "store it
            // raw". Everything the processor reads survives.
            $table->text('payload');
            // SHA-256 of the bytes that actually arrived, before redaction.
            // This is what makes the redaction honest: the signature was
            // checked against those bytes, and this says what they were
            // without keeping them.
            $table->char('payload_digest', 64);
            // What the event is about, lifted out only to find the tenant and
            // to have something to ask the provider about. Never used as truth.
            //
            // 255 rather than the shortest value a provider happens to send
            // today: an over-length insert is a 22001, which reaches the
            // provider as a 500, which it retries and then disables the
            // endpoint over. Losing the channel is the expensive failure here.
            $table->string('object_reference', 255)->nullable();
            $table->timestampTz('provider_created_at')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('created_at');

            // One row per provider event. The second delivery of the same
            // event — which is normal, Stripe retries — finds this and gets a
            // 200 without anything being processed again.
            $table->unique(['provider', 'external_event_id']);
            $table->index('object_reference');
        });

        Schema::create('gateway_event_processing', function (Blueprint $table): void {
            $table->uuid('gateway_event_id')->primary();
            // Worked out from the object the event names, once we have asked
            // the provider. Null until then, and null for ever on an event
            // about an object we do not know.
            $table->uuid('resolved_tenant_id')->nullable();
            $table->string('state', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            // The provider's own moment for the object as we last saw it. An
            // event that arrives late must not push an older version over a
            // newer one, and this is what that is decided from.
            $table->timestampTz('object_version_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampsTz();

            $table->foreign('gateway_event_id')->references('id')->on('gateway_events');
            // The dead letter reads this, and so does the replay.
            $table->index(['state', 'created_at']);
        });

        DB::statement(
            "alter table gateway_event_processing add constraint gateway_event_processing_state_known
             check (state in ('pending', 'processed', 'ignored', 'failed'))"
        );

        // A processed row says when; a pending one cannot. Without this the
        // two columns and the state drift apart and every reader has to guess
        // which one is the truth.
        DB::statement(
            "alter table gateway_event_processing add constraint gateway_event_processing_state_consistent
             check (
               (state = 'processed' and processed_at is not null and failed_at is null)
               or (state = 'ignored' and processed_at is not null and failed_at is null)
               or (state = 'failed' and failed_at is not null)
               or (state = 'pending' and processed_at is null)
             )"
        );

        $role = $this->appRole();

        // Append-only by grant, not by application logic: the role may read
        // and insert, and nothing it can do afterwards changes what the
        // provider said.
        DB::statement("grant select, insert on gateway_events to {$role}");
        // The work state is the mutable half, and that is the whole reason it
        // is a separate table. No DELETE: a failed event that disappears is an
        // event nobody has to explain.
        DB::statement("grant select, insert, update on gateway_event_processing to {$role}");

        $this->createRemovalGuard();
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists gateway_events_no_delete on gateway_events');
        DB::statement('drop trigger if exists gateway_events_no_truncate on gateway_events');
        DB::statement('drop function if exists ventpay_refuse_gateway_event_removal()');

        Schema::dropIfExists('gateway_event_processing');
        Schema::dropIfExists('gateway_events');
    }

    /**
     * The same guard the journal has, for the same reason.
     *
     * A missing DELETE grant is not enough on its own: PostgreSQL runs a
     * foreign key's referential actions with privilege checks bypassed, so a
     * cascade from anywhere would take these rows with it. The owner stays
     * allowed through — an erasure is a deliberate act on the owner
     * connection.
     */
    private function createRemovalGuard(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_gateway_event_removal() returns trigger as $ventpay$
            begin
              -- session_user, not current_user: inside a cascaded delete
              -- current_user is already the table owner, and the check would
              -- pass for everybody.
              if session_user <> (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
                raise exception 'A gateway event is append-only: % on % is refused', tg_op, tg_table_name
                  using errcode = 'insufficient_privilege';
              end if;

              return case tg_op when 'DELETE' then old else null end;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create trigger gateway_events_no_delete before delete on gateway_events
             for each row execute function ventpay_refuse_gateway_event_removal()'
        );

        DB::statement(
            'create trigger gateway_events_no_truncate before truncate on gateway_events
             for each statement execute function ventpay_refuse_gateway_event_removal()'
        );
    }

    private function appRole(): string
    {
        return (string) Config::get('ventpay.tenancy.app_role');
    }
};
