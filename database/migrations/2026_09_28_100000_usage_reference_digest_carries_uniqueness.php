<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The uniqueness moves off the column that has to be redactable, and into a
 * table of its own.
 *
 * The reference is two things at once, and they pull apart. It is the
 * IDEMPOTENCY KEY — the same batch must cost money once, for ever — and it is
 * a THIRD PARTY'S STRING, which reporters fill with usernames and e-mail
 * addresses and which therefore has to end. Redacting it to keep the second
 * promise broke the first: the original value became free again, and the same
 * batch could be reported and billed a second time. Measured. That is the
 * double-billing prohibition, arrived at through a retention sweep.
 *
 * So a DIGEST carries the uniqueness and never changes, and the plaintext
 * becomes ordinary redactable data. Keyed, not plain: a bare digest of a
 * low-entropy string like an address is reversible by anybody with a word
 * list, so an unkeyed one would leave a PII proxy behind exactly where the
 * redaction was supposed to remove it.
 *
 * WHY A SEPARATE TABLE, and not a column. A keyed digest has to be rotatable,
 * and two keys produce two different digests of the same reference — so a
 * unique index over one digest column per row cannot see that they are the
 * same report. Measured, and it needs no race: during a rolling deploy one
 * process knows `{v1}` and the next knows `{v1, v2}`, the reporter retries,
 * lands on the older one, and the batch is written a second time under the
 * older key. Two rows, two hundred units, one report. A table with ONE ROW PER
 * KEY puts every spelling of the identity into the same unique index, so the
 * process that only knows `v1` collides with the `v1` row the newer process
 * wrote — and the database decides again, which is the whole reason the
 * uniqueness is an index and not a check.
 *
 * Retiring a key is therefore the one destructive act: it frees exactly the
 * references only that key spelled, and `ventpay:verify-deployment` counts
 * them so it cannot happen by accident.
 *
 * And the application role loses the ability to write the reference at all.
 * Redaction is the owner's, the way pruning is — a record the request path can
 * rewrite is not a record, which is the rule the prune command already states
 * about DELETE.
 *
 * THIS MIGRATION REFUSES A NON-EMPTY TABLE. It has no way to compute the
 * digests of rows that already exist: the secret is not the migration's to
 * know, and a keyed digest cannot be derived from the plaintext by SQL. An
 * earlier version backfilled `sha256(id)` — a value of the right shape and the
 * wrong construction, unique per row and therefore matching nothing the
 * application would ever compute again. Measured: such a row could be reported
 * and billed a second time. A backfill that cannot be correct should not be
 * attempted; it should stop and say what a human has to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->refuseExistingRows();

        // The identity leaves `usage_records` entirely. Leaving a digest column
        // behind would invite a second, narrower answer to "is this the same
        // report" — and the packet has now been wrong twice in exactly that
        // way, once on the message and once on the lookup.
        DB::statement('alter table usage_records drop constraint if exists usage_records_one_per_reference');

        Schema::create('usage_reference_digests', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->string('meter_key', 64);
            // WHICH key spelled this digest. Rotation is additive: a new key
            // adds a row, it does not replace one — because a redacted
            // reference can never be re-digested, its message is gone.
            $table->string('digest_key_id', 16);
            // `varchar`, not `char`: bpchar comparison ignores trailing spaces,
            // and an identity should not have two spellings for any reason.
            $table->string('reference_digest', 64);
            $table->uuid('usage_record_id');
            $table->timestampTz('created_at');

            // No surrogate key. The row IS the identity, and a made-up uuid
            // beside it would only be a second way to name the same thing —
            // one that the ordering tests measured, because minting it moved
            // every pinned uuid in the suite by one.
            $table->primary(['tenant_id', 'usage_record_id', 'digest_key_id']);
            // THE guarantee. Every key's spelling of the identity lands in one
            // index, so a process that knows only the old key still collides.
            $table->unique(
                ['tenant_id', 'meter_key', 'reference_digest'],
                'usage_reference_digests_one_per_reference'
            );
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'usage_record_id'])
                ->references(['tenant_id', 'id'])
                ->on('usage_records')
                ->cascadeOnDelete();
            // "Which spellings does this record have" — what the retirement
            // diagnostic asks, once per key.
            $table->index(['tenant_id', 'usage_record_id'], 'usage_reference_digests_by_record');
        });

        // Insert and read, nothing else. An identity row that can be updated is
        // not an identity, and one that can be deleted frees the batch.
        TenantPolicy::apply('usage_reference_digests', ['select', 'insert']);

        // Only the MESSAGE moves. With the digest columns gone from this table
        // the clause list is the one `..._100300` already installed, and the
        // behaviour is identical; what changes is that the exception now names
        // redaction among the three things that may move, which is what an
        // operator reads when it fires. Left explicit rather than implied,
        // because a reader comparing the two files should not have to diff
        // them to find out whether anything else changed.
        DB::statement(
            "create or replace function ventpay_usage_is_append_only() returns trigger as $$
             begin
                if new.id is distinct from old.id
                    or new.subscription_id is distinct from old.subscription_id
                    or new.meter_key is distinct from old.meter_key
                    or new.quantity is distinct from old.quantity
                    or new.occurred_at is distinct from old.occurred_at
                    or new.recorded_at is distinct from old.recorded_at
                    or new.sequence is distinct from old.sequence
                then
                    raise exception 'A usage record is evidence; only its billing reference, its redaction and its voiding may change.';
                end if;

                if new.reference is distinct from old.reference then
                    if old.billed_on_document_id is null
                        or old.reference like '[retention]-%'
                        or new.reference <> '[retention]-' || old.id::text
                    then
                        raise exception 'A usage reference may only be redacted, once, after it has been billed.';
                    end if;
                end if;

                if old.billed_on_document_id is not null
                    and new.billed_on_document_id is distinct from old.billed_on_document_id
                then
                    raise exception 'A usage record has already been billed; its document cannot change.';
                end if;

                if old.billed_on_document_id is not null
                    and new.voided_at is distinct from old.voided_at
                then
                    raise exception 'A usage record has already been billed; correct it with a credit note, not by voiding it.';
                end if;

                if old.voided_at is not null then
                    raise exception 'A voided usage record does not come back.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );

        // Column-level, replacing the table-wide grant: the request path may
        // move a delivery's billing reference and void it, and nothing else.
        // Redaction belongs to the owner, like pruning.
        DB::statement('revoke update on usage_records from '.$this->role());
        DB::statement(
            'grant update (billed_on_document_id, voided_at, void_reason) on usage_records to '.$this->role()
        );
    }

    /**
     * The `down()` is DESTRUCTIVE in a way the `up()` cannot undo, so it
     * refuses the same case for the same reason.
     *
     * Rolling back drops every identity row and puts the uniqueness back on the
     * redactable plaintext — which is precisely the double-billing state this
     * migration exists to leave. And there is no way forward afterwards: the
     * `up()` refuses a non-empty `usage_records`, and the digests it would need
     * have just been deleted. An operator who ran `migrate:rollback` to undo a
     * bad deploy would find both directions closed. Measured.
     *
     * Empty, it is an ordinary reversal and `migrate:refresh` stays green.
     *
     * Two of the tolerances here are NOT measured by the suite: that a missing
     * table is survivable, and that the constraint is re-added with `if
     * exists` first. Both matter only after a half-applied `up()`, and the
     * suite never rolls back — `RefreshesSchema` uses `migrate:fresh`, which
     * calls no `down()` at all. They were measured by hand against a stale
     * development database, which is exactly the state they exist for.
     */
    public function down(): void
    {
        // The table may not be there at all — a rollback over a migration whose
        // `up()` refused, or a database that never got this far. Nothing to
        // protect then, and a guard that crashes on the empty case would make
        // `migrate:refresh` impossible.
        $identities = Schema::hasTable('usage_reference_digests')
            ? $this->countIgnoringRowSecurity('usage_reference_digests')
            : 0;

        if ($identities > 0) {
            throw new RuntimeException(
                'usage_reference_digests holds '.$identities.' identities, and rolling back '
                .'would delete them and hand uniqueness back to the redactable reference — the '
                .'double-billing state this migration removed. There is no way forward from there '
                .'either, because up() refuses a non-empty usage_records. Decide deliberately, and '
                .'empty the table by hand if that is really the decision.'
            );
        }

        DB::statement('revoke update (billed_on_document_id, voided_at, void_reason) on usage_records from '.$this->role());
        DB::statement('grant update on usage_records to '.$this->role());

        Schema::dropIfExists('usage_reference_digests');

        // `if exists` first: a rollback may be undoing an `up()` that refused
        // partway, and then the constraint was never dropped. A `down()` that
        // only works after a complete `up()` is a `down()` nobody can use in
        // the situation they actually reach for it.
        DB::statement('alter table usage_records drop constraint if exists usage_records_one_per_reference');
        DB::statement(
            'alter table usage_records add constraint usage_records_one_per_reference
             unique (tenant_id, meter_key, reference)'
        );
    }

    /**
     * A keyed digest cannot be computed in SQL, and guessing at one is worse
     * than stopping: a row whose digest matches nothing the application will
     * ever compute is a batch that can be billed twice.
     *
     * The count has to be HONEST, and by default it is not. `usage_records`
     * carries `force row level security`, which applies to the table owner as
     * well, and a migration binds no tenant — so a plain `count(*)` answers
     * zero however full the table is, and the guard would quietly wave through
     * exactly the case it exists for.
     *
     * Lifting FORCE for the length of the count is what the owner can always
     * do, whoever it is. `set row_security to off` is the tempting one-liner
     * and it is wrong here: Postgres then REFUSES the query for any role the
     * policies still apply to, so on a deployment whose owner is not a
     * superuser the guard would not fail safe, it would simply never let the
     * migration run. Whether the production owner is a superuser is not
     * knowable from this repository, and a migration should not need to know.
     */
    private function refuseExistingRows(): void
    {
        if ($this->countIgnoringRowSecurity('usage_records') > 0) {
            throw new RuntimeException(
                'usage_records already holds rows, and their reference digests '
                .'cannot be computed by a migration: the digest is keyed, and the key is not the '
                ."migration's to know. Every row needs an identity written with the "
                .'application\'s own key — reading each reference, computing its digest and '
                .'inserting it into usage_reference_digests — before this migration can run. '
                .'No such command exists yet; writing it is part of the work of having data here.'
            );
        }
    }

    /**
     * An HONEST count on a table under `force row level security`.
     *
     * Both guards need one, and the second was written without it: a plain
     * `count(*)` answers zero however full the table is, because FORCE applies
     * to the owner too and a migration binds no tenant. That made the `down()`
     * guard blind on any deployment whose owner is not a superuser — it would
     * have waved the rollback through and dropped every identity, which is the
     * exact case it exists to stop. Dev and CI never show it, because their
     * owner is a superuser with BYPASSRLS.
     *
     * Lifting FORCE for the length of the count is what the owner can always
     * do, whoever it is. `set row_security to off` is the tempting one-liner
     * and is worse: Postgres then REFUSES the query for any role the policies
     * still apply to, so a non-superuser owner could never run the migration
     * at all.
     */
    private function countIgnoringRowSecurity(string $table): int
    {
        try {
            DB::statement('alter table '.$table.' no force row level security');
        } catch (QueryException $exception) {
            // Not the owner, so the count would be a filtered one — and a
            // filtered count answering zero is exactly the false all-clear
            // these guards exist to prevent.
            throw new RuntimeException(
                "Cannot tell whether {$table} is empty: row level security hides part of the "
                .'table from this role, so a count is not an answer. Run this migration as the '
                .'table owner. ('.$exception->getMessage().')'
            );
        }

        try {
            /** @var object{total: int}|null $count */
            $count = DB::selectOne('select count(*) as total from '.$table);
        } finally {
            DB::statement('alter table '.$table.' force row level security');
        }

        return (int) ($count->total ?? 0);
    }

    private function role(): string
    {
        $role = (string) config('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $role) !== 1) {
            throw new RuntimeException("Refusing to grant to '{$role}'.");
        }

        return $role;
    }
};
