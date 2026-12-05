<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_continuity_counts', function (Blueprint $table) {
            $table->uuid('request_id')->nullable()->unique();
            $table->unsignedBigInteger('supersedes_id')->nullable()->unique();
            $table->string('ledger_revision', 64)->nullable();
        });
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_count_identity_scope UNIQUE(id,site_id,business_date)');
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_count_previous_scope FOREIGN KEY(supersedes_id,site_id,business_date) REFERENCES cash_continuity_counts(id,site_id,business_date) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_count_revision_valid CHECK (ledger_revision IS NULL OR ledger_revision ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_count_successor_valid CHECK ((supersedes_id IS NULL AND request_id IS NULL) OR (supersedes_id IS NOT NULL AND request_id IS NOT NULL AND supersedes_id < id AND ledger_revision IS NOT NULL AND reason IS NOT NULL AND length(btrim(reason))>=3))');
        DB::statement('ALTER TABLE cash_continuity_counts DROP CONSTRAINT cash_continuity_counts_site_id_business_date_unique');
        DB::statement('CREATE UNIQUE INDEX cash_count_one_root ON cash_continuity_counts(site_id,business_date) WHERE supersedes_id IS NULL');
        DB::statement('CREATE INDEX cash_count_history ON cash_continuity_counts(site_id,business_date DESC,id DESC)');
    }

    public function down(): void
    {
        // Laravel DatabaseMigrations rolls back each isolated concurrency test.
        // Never permit this schema rollback on a commercial database.
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'mouhim_test'
            || DB::table('cash_continuity_counts')->whereNotNull('supersedes_id')->exists()) {
            throw new RuntimeException('Versioned financial counts require a forward recovery migration.');
        }
        DB::statement('DROP INDEX cash_count_one_root');
        DB::statement('DROP INDEX cash_count_history');
        DB::statement('ALTER TABLE cash_continuity_counts DROP CONSTRAINT cash_count_previous_scope, DROP CONSTRAINT cash_count_identity_scope, DROP CONSTRAINT cash_count_revision_valid, DROP CONSTRAINT cash_count_successor_valid');
        DB::statement('ALTER TABLE cash_continuity_counts DROP COLUMN supersedes_id, DROP COLUMN request_id, DROP COLUMN ledger_revision');
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_continuity_counts_site_id_business_date_unique UNIQUE(site_id,business_date)');
    }
};
