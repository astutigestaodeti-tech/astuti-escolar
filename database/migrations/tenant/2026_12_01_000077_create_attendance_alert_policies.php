<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('attendance_alert_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_year_id')->constrained('school_years')->restrictOnDelete();
            $table->string('modality', 24);
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('consecutive_days');
            $table->unsignedSmallInteger('monthly_percentage');
            $table->unsignedSmallInteger('legal_percentage');
            $table->unsignedSmallInteger('eja_minimum')->nullable();
            $table->uuid('created_by');
            $table->timestampTz('created_at');
            $table->unique(['school_year_id', 'modality', 'version'], 'attendance_alert_policy_version_unique');
        });
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE attendance_alert_policies
    ADD CONSTRAINT attendance_alert_policy_values CHECK (
        modality IN ('fundamental', 'pre_school', 'nursery', 'eja', 'other')
        AND version >= 1 AND consecutive_days BETWEEN 1 AND 30
        AND monthly_percentage BETWEEN 1 AND 100 AND legal_percentage BETWEEN 1 AND 30
        AND ((modality = 'eja' AND eja_minimum IS NOT NULL AND eja_minimum BETWEEN 1 AND 100)
             OR (modality <> 'eja' AND eja_minimum IS NULL))
    );
CREATE FUNCTION block_attendance_alert_policy_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Versão de parâmetro de frequência é imutável';
END;
$$;
CREATE TRIGGER attendance_alert_policy_immutable
    BEFORE UPDATE OR DELETE ON attendance_alert_policies
    FOR EACH ROW EXECUTE FUNCTION block_attendance_alert_policy_mutation();
SQL);
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('attendance_alert_policies');
        DB::connection('tenant')->unprepared('DROP FUNCTION IF EXISTS block_attendance_alert_policy_mutation()');
    }
};
