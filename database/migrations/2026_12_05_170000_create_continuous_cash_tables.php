<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_continuity_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->string('cadence', 10);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['site_id', 'business_date', 'id']);
        });
        Schema::create('cash_continuity_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->bigInteger('amount_cents');
            $table->string('reason', 500);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
        });
        Schema::create('cash_continuity_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->bigInteger('expected_cents')->nullable();
            $table->bigInteger('counted_cents');
            $table->bigInteger('difference_cents')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['site_id', 'business_date']);
        });
        Schema::create('cash_continuity_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->string('kind', 12);
            $table->bigInteger('signed_cents');
            $table->string('reason', 500);
            $table->foreignId('count_id')->nullable()->unique()->constrained('cash_continuity_counts')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['site_id', 'business_date']);
        });
        DB::statement("ALTER TABLE cash_continuity_policies ADD CONSTRAINT cash_continuity_cadence_valid CHECK (cadence::text = ANY (ARRAY['daily','weekly','monthly','manual']::text[]))");
        DB::statement('ALTER TABLE cash_continuity_openings ADD CHECK (amount_cents BETWEEN 0 AND 10000000000)');
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_continuity_count_range CHECK (counted_cents BETWEEN 0 AND 10000000000)');
        DB::statement('ALTER TABLE cash_continuity_counts ADD CONSTRAINT cash_continuity_count_difference CHECK ((expected_cents IS NULL AND difference_cents IS NULL) OR (expected_cents IS NOT NULL AND difference_cents IS NOT NULL AND difference_cents = counted_cents - expected_cents))');
        DB::statement('ALTER TABLE cash_continuity_adjustments ADD CONSTRAINT cash_continuity_adjustment_range CHECK (signed_cents BETWEEN -10000000000 AND 10000000000)');
        DB::statement("ALTER TABLE cash_continuity_adjustments ADD CONSTRAINT cash_continuity_adjustment_kind CHECK ((kind='deposit' AND signed_cents>0 AND count_id IS NULL) OR (kind='withdrawal' AND signed_cents<0 AND count_id IS NULL) OR (kind='variance' AND signed_cents<>0 AND count_id IS NOT NULL))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cash_continuity_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'cash continuity records are append-only';
            END;
            $$ LANGUAGE plpgsql;
            SQL);
        foreach (['policies', 'openings', 'counts', 'adjustments'] as $suffix) {
            $table = 'cash_continuity_'.$suffix;
            DB::statement("CREATE TRIGGER cash_continuity_no_mutation BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION cash_continuity_append_only()");
            DB::statement("CREATE TRIGGER cash_continuity_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION cash_continuity_append_only()");
        }
    }

    public function down(): void
    {
        foreach (['adjustments', 'counts', 'openings', 'policies'] as $suffix) {
            Schema::dropIfExists('cash_continuity_'.$suffix);
        }
        DB::statement('DROP FUNCTION IF EXISTS cash_continuity_append_only()');
    }
};
