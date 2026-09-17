<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The uniqueness moves off the column that has to be redactable.
 *
 * The reference is two things at once, and they pull apart. It is the
 * IDEMPOTENCY KEY — the same batch must cost money once, for ever — and it is
 * a THIRD PARTY'S STRING, which reporters fill with usernames and e-mail
 * addresses and which therefore has to end. Redacting it to keep the second
 * promise broke the first: the original value became free again, and the same
 * batch could be reported and billed a second time. Measured. That is the
 * double-billing prohibition, arrived at through a retention sweep.
 *
 * So the digest carries the uniqueness and never changes, and the plaintext
 * becomes ordinary redactable data. Keyed, not plain: a bare digest of a
 * low-entropy string like an address is reversible by anybody with a word
 * list, so an unkeyed one would leave a PII proxy behind exactly where the
 * redaction was supposed to remove it.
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
 * attempted; it should stop and say what a human has to do. There is no
 * production data, so the refusal costs nothing today and is the whole
 * protection on the day there is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->refuseExistingRows();

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->char('reference_digest', 64);
            // WHICH key made the digest. Without it a rotated secret would
            // free every past reference at once — and a redacted reference can
            // never be re-digested, because the message is gone, so those rows
            // could not be migrated to a new key even by hand.
            $table->string('digest_key_id', 16);
        });

        // It is a CONSTRAINT, not a bare index — Laravel's unique() makes one —
        // so the index cannot be dropped out from under it.
        DB::statement('alter table usage_records drop constraint usage_records_one_per_reference');

        DB::statement(
            'alter table usage_records add constraint usage_records_one_per_reference
             unique (tenant_id, meter_key, reference_digest)'
        );

        // The reference can move only in the redacting direction; the digest
        // cannot move at all.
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
                    or new.reference_digest is distinct from old.reference_digest
                    or new.digest_key_id is distinct from old.digest_key_id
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

    public function down(): void
    {
        DB::statement('revoke update (billed_on_document_id, voided_at, void_reason) on usage_records from '.$this->role());
        DB::statement('grant update on usage_records to '.$this->role());
        DB::statement('alter table usage_records drop constraint if exists usage_records_one_per_reference');
        DB::statement(
            'alter table usage_records add constraint usage_records_one_per_reference
             unique (tenant_id, meter_key, reference)'
        );

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn(['reference_digest', 'digest_key_id']);
        });
    }

    /**
     * A keyed digest cannot be computed in SQL, and guessing at one is worse
     * than stopping: a row whose digest matches nothing the application will
     * ever compute is a batch that can be billed twice.
     */
    private function refuseExistingRows(): void
    {
        /** @var object{total: int}|null $count */
        $count = DB::selectOne('select count(*) as total from usage_records');

        if ($count !== null && (int) $count->total > 0) {
            throw new RuntimeException(
                'usage_records already holds '.$count->total.' rows, and their reference digests '
                .'cannot be computed by a migration: the digest is keyed, and the key is not the '
                ."migration's to know. Re-digest them with the application's own key first "
                .'(a one-off command that reads each reference and writes its digest and key id), '
                .'then run this migration.'
            );
        }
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
