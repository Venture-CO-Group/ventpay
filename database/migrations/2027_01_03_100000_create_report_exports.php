<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting report files waiting to be fetched, or a promise of one (M7.10).
 *
 * One row per request: the month, the format, the locale and who asked. The
 * file itself is on the local disk (`TODO ventVault`) under the tenant's and
 * the world's directory; the row says until when the download works. It names
 * no figure and no customer: the file is built from the same Domain reads the
 * screens use. Tenant policy and mode policy, like `admin_exports`: a test
 * world export is not visible from the live world, and the other way round.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('admin_subject', 255);
            $table->unsignedSmallInteger('period_year');
            $table->unsignedSmallInteger('period_month');
            $table->string('format', 8);
            $table->string('locale', 8);
            $table->string('status', 12);
            // Whether the file said IDEIGLENES / PROVISIONAL when it was made.
            $table->boolean('provisional')->nullable();
            $table->string('path')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'livemode', 'admin_subject', 'created_at']);
        });

        DB::statement("alter table report_exports add constraint report_exports_status_valid check (status in ('queued', 'ready', 'failed'))");
        DB::statement("alter table report_exports add constraint report_exports_format_valid check (format in ('csv', 'xlsx', 'pdf'))");
        DB::statement('alter table report_exports add constraint report_exports_month_valid check (period_month between 1 and 12)');

        TenantPolicy::apply('report_exports');
        ModePolicy::apply('report_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
