<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('assessment_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_year_id')->constrained('school_years')->restrictOnDelete();
            $table->string('stage_group', 16);
            $table->unsignedInteger('version');
            $table->boolean('compatible')->default(false);
            $table->string('form', 24);
            $table->unsignedSmallInteger('maximum');
            $table->unsignedTinyInteger('decimals');
            $table->double('minimum');
            $table->double('attendance_minimum');
            $table->string('formula', 16);
            $table->jsonb('weights');
            $table->string('rounding', 16);
            $table->jsonb('concepts');
            $table->boolean('instruments')->default(false);
            $table->boolean('recalculated')->default(false);
            $table->string('reason', 500)->nullable();
            $table->uuid('created_by');
            $table->timestampTz('created_at');
            $table->unique(['school_year_id', 'stage_group', 'version'], 'assessment_policies_version_unique');
        });
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE assessment_policies ADD CONSTRAINT assessment_policies_group_check CHECK (stage_group IN (\'infant\', \'early\', \'late\', \'eja\') AND version >= 1)');
        $db->statement('ALTER TABLE assessment_policies ADD CONSTRAINT assessment_policies_values_check CHECK (form IN (\'numeric\', \'concept\', \'opinion\', \'numeric_opinion\') AND maximum IN (10, 100) AND decimals BETWEEN 0 AND 2 AND minimum BETWEEN 0 AND maximum AND attendance_minimum BETWEEN 0 AND 100 AND formula IN (\'arithmetic\', \'weighted\') AND rounding IN (\'none\', \'tenth\', \'half\') AND jsonb_typeof(weights) = \'array\' AND jsonb_typeof(concepts) = \'array\')');
        $db->statement('ALTER TABLE assessment_policies ADD CONSTRAINT assessment_policies_revision_check CHECK (NOT recalculated OR (reason IS NOT NULL AND length(btrim(reason)) >= 10))');
        // Alargamento sem perda dos valores existentes. A política de entrada
        // limita a escala e precisão por matrícula; o banco mantém o teto absoluto.
        $db->statement('ALTER TABLE grade_entries DROP CONSTRAINT grade_entries_value_check');
        $db->statement('ALTER TABLE grade_entries ALTER COLUMN grade TYPE numeric(5,2)');
        $db->statement('ALTER TABLE grade_entries ADD CONSTRAINT grade_entries_value_check CHECK (grade IS NULL OR (grade >= 0 AND grade <= 100))');
        $db->unprepared(<<<'SQL'
CREATE FUNCTION guard_assessment_grade() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    class_code integer;
    enrollment_code integer;
    year_id uuid;
    policy_group text;
    policy_max integer := 10;
    policy_decimals integer := 1;
    policy_form text := 'numeric';
BEGIN
    IF NEW.grade IS NULL THEN
        RETURN NEW;
    END IF;
    SELECT c.school_year_id, census.inep_stage_code, e.inep_stage_code
      INTO year_id, class_code, enrollment_code
      FROM school_classes c
      JOIN student_enrollments e ON e.id = NEW.student_enrollment_id
      LEFT JOIN school_class_census census ON census.school_class_id = c.id
     WHERE c.id = NEW.school_class_id;
    IF class_code IS NULL OR class_code IN (22, 23, 56) THEN
        class_code := enrollment_code;
    END IF;
    policy_group := CASE
        WHEN class_code IN (1,2,3) THEN 'infant'
        WHEN class_code IN (14,15,16,17,18) THEN 'early'
        WHEN class_code IN (19,20,21,41) THEN 'late'
        WHEN class_code IN (67,69,70,71,72,73,74) THEN 'eja'
        ELSE NULL END;
    SELECT maximum, decimals, form INTO policy_max, policy_decimals, policy_form
      FROM assessment_policies WHERE school_year_id = year_id AND stage_group = policy_group
      ORDER BY version DESC LIMIT 1;
    IF NOT FOUND THEN
        policy_max := 10;
        policy_decimals := 1;
        policy_form := CASE WHEN policy_group = 'infant' THEN 'opinion' ELSE 'numeric' END;
    END IF;
    IF policy_form NOT IN ('numeric', 'numeric_opinion') OR NEW.grade > policy_max OR NEW.grade <> round(NEW.grade, policy_decimals) THEN
        RAISE EXCEPTION 'Nota incompatível com a política de avaliação da etapa.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER grade_entries_assessment_policy_guard
BEFORE INSERT OR UPDATE OF grade, school_class_id, student_enrollment_id ON grade_entries
FOR EACH ROW EXECUTE FUNCTION guard_assessment_grade();

CREATE FUNCTION protect_assessment_policy_version() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Versão de política de avaliação é imutável.' USING ERRCODE = '23514';
END;
$$;
CREATE TRIGGER assessment_policies_immutable_update BEFORE UPDATE ON assessment_policies
FOR EACH ROW EXECUTE FUNCTION protect_assessment_policy_version();
SQL);
        Schema::connection('tenant')->table('student_final_results', function (Blueprint $table): void {
            $table->foreignUuid('assessment_policy_id')->nullable()->constrained('assessment_policies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        if ($db->table('assessment_policies')->exists()
            || $db->table('grade_entries')->whereRaw('grade > 10 OR grade <> round(grade, 1)')->exists()) {
            throw new RuntimeException('Não reverta políticas ou notas com escala/precisão nova: preserve o histórico.');
        }
        Schema::connection('tenant')->table('student_final_results', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assessment_policy_id');
        });
        $db->statement('DROP TRIGGER IF EXISTS grade_entries_assessment_policy_guard ON grade_entries');
        $db->statement('DROP FUNCTION IF EXISTS guard_assessment_grade()');
        $db->statement('DROP TRIGGER IF EXISTS assessment_policies_immutable_update ON assessment_policies');
        $db->statement('DROP FUNCTION IF EXISTS protect_assessment_policy_version()');
        $db->statement('ALTER TABLE grade_entries DROP CONSTRAINT grade_entries_value_check');
        $db->statement('ALTER TABLE grade_entries ALTER COLUMN grade TYPE numeric(3,1)');
        $db->statement('ALTER TABLE grade_entries ADD CONSTRAINT grade_entries_value_check CHECK (grade IS NULL OR (grade >= 0 AND grade <= 10))');
        Schema::connection('tenant')->dropIfExists('assessment_policies');
    }
};
