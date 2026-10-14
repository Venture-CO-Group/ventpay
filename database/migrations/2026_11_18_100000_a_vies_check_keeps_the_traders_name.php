<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reverse charge needs the name too, not only a valid number (HUMAN-QUEUE #75,
 * 282/2011/EU vhr. 18. cikk (1) a)): a consumer quoting any real company's
 * valid VAT number got 0%. The service's answer carries the trader's name; it
 * is kept with the check (a cached check stands in during an outage and must
 * be able to say the same), and a name that does not match the billing name
 * sends the document to a person — a new review reason on both tables that
 * hold one.
 *
 * Widening a CHECK is drop-and-add in one transaction; every existing row
 * already satisfies the wider list.
 */
return new class extends Migration
{
    private const DETERMINATION = ['contradicting_evidence', 'insufficient_evidence', 'verification_unavailable', 'no_rule'];

    private const DOCUMENT = ['contradicting_evidence', 'insufficient_evidence', 'verification_unavailable',
        'no_rule', 'no_rate', 'rate_changed_within_document', 'invalid_tax_identity'];

    public function up(): void
    {
        Schema::table('vies_checks', function (Blueprint $table): void {
            // The trader's name as the service reported it; null where the
            // member state does not disclose it ('---').
            $table->string('trader_name', 255)->nullable();
        });

        $this->reasons([...self::DETERMINATION, 'vies_name_mismatch'], [...self::DOCUMENT, 'vies_name_mismatch']);
    }

    public function down(): void
    {
        $this->reasons(self::DETERMINATION, self::DOCUMENT);

        Schema::table('vies_checks', function (Blueprint $table): void {
            $table->dropColumn('trader_name');
        });
    }

    /**
     * @param  list<string>  $determination
     * @param  list<string>  $document
     */
    private function reasons(array $determination, array $document): void
    {
        $list = fn (array $values): string => "'".implode("', '", $values)."'";

        DB::transaction(function () use ($determination, $document, $list): void {
            // A short wait for the lock, not a queue behind a long transaction.
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table tax_determinations drop constraint tax_determinations_reason_allowed');
            DB::statement('alter table tax_determinations add constraint tax_determinations_reason_allowed
                check (review_reason is null or review_reason in ('.$list($determination).'))');

            DB::statement('alter table billing_documents drop constraint billing_documents_tax_review_reason_known');
            DB::statement('alter table billing_documents add constraint billing_documents_tax_review_reason_known
                check (tax_review_reason is null or tax_review_reason in ('.$list($document).'))');
        });
    }
};
