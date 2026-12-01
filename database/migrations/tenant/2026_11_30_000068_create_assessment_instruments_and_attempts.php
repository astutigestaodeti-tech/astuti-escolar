<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $schema->table('assessment_policies', function (Blueprint $table): void {
            $table->boolean('parallel_recovery')->default(false);
            $table->boolean('final_recovery')->default(false);
            $table->string('recovery_rule', 12)->default('highest');
        });
        $schema->create('assessment_instruments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->foreignUuid('academic_period_id')->constrained('academic_periods')->restrictOnDelete();
            $table->foreignUuid('curricular_component_id')->constrained('curricular_components')->restrictOnDelete();
            $table->foreignUuid('assessment_policy_id')->constrained('assessment_policies')->restrictOnDelete();
            $table->string('stage_group', 16);
            $table->string('name', 120);
            $table->date('assessment_date');
            $table->decimal('weight', 7, 2);
            $table->uuid('recorded_by');
            $table->uuid('updated_by');
            $table->string('change_reason', 500)->nullable();
            $table->timestampsTz();
            $table->index(['school_class_id', 'academic_period_id', 'curricular_component_id'], 'assessment_instruments_scope_idx');
        });
        $schema->create('assessment_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->foreignUuid('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->foreignUuid('academic_period_id')->constrained('academic_periods')->restrictOnDelete();
            $table->foreignUuid('curricular_component_id')->constrained('curricular_components')->restrictOnDelete();
            $table->foreignUuid('assessment_policy_id')->constrained('assessment_policies')->restrictOnDelete();
            $table->foreignUuid('assessment_instrument_id')->nullable()->constrained('assessment_instruments')->restrictOnDelete();
            $table->string('stage_group', 16);
            $table->string('kind', 12);
            $table->string('target_key', 48);
            $table->unsignedInteger('revision');
            $table->date('assessment_date');
            $table->decimal('grade', 5, 2)->nullable();
            $table->string('reason', 500)->nullable();
            $table->uuid('recorded_by');
            $table->timestampTz('created_at');
            $table->unique(['student_enrollment_id', 'academic_period_id', 'curricular_component_id', 'target_key', 'revision'], 'assessment_attempts_revision_unique');
            $table->index(['school_class_id', 'student_enrollment_id', 'academic_period_id'], 'assessment_attempts_scope_idx');
        });
        $schema->table('student_final_results', function (Blueprint $table): void {
            $table->string('assessment_input_hash', 64)->nullable();
        });
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE assessment_policies ADD CONSTRAINT assessment_recovery_rule_check CHECK (recovery_rule IN (\'highest\', \'average\'))');
        $db->statement('ALTER TABLE assessment_instruments ADD CONSTRAINT assessment_instruments_weight_check CHECK (weight > 0 AND weight <= 1000)');
        $db->statement('ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_grade_check CHECK (grade IS NULL OR grade BETWEEN 0 AND 100)');
        $db->statement('ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_kind_check CHECK (revision >= 1 AND ((kind = \'instrument\' AND assessment_instrument_id IS NOT NULL AND target_key = \'instrument:\' || assessment_instrument_id::text) OR (kind IN (\'parallel\', \'final\') AND assessment_instrument_id IS NULL AND target_key = kind)))');
        $db->statement('ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_reason_check CHECK (reason IS NULL OR length(btrim(reason)) BETWEEN 10 AND 500)');
        $db->unprepared(<<<'SQL'
CREATE FUNCTION guard_assessment_supplemental() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    year_id uuid;
    class_code integer;
    enrollment_code integer;
    expected_group text;
    p assessment_policies%ROWTYPE;
    period academic_periods%ROWTYPE;
    instrument assessment_instruments%ROWTYPE;
BEGIN
    SELECT c.school_year_id, census.inep_stage_code INTO year_id, class_code
      FROM school_classes c LEFT JOIN school_class_census census ON census.school_class_id = c.id
     WHERE c.id = NEW.school_class_id;
    SELECT * INTO p FROM assessment_policies WHERE id = NEW.assessment_policy_id;
    SELECT * INTO period FROM academic_periods WHERE id = NEW.academic_period_id;
    IF p.school_year_id IS DISTINCT FROM year_id OR period.school_year_id IS DISTINCT FROM year_id
        OR p.stage_group IS DISTINCT FROM NEW.stage_group OR p.form NOT IN ('numeric', 'numeric_opinion')
        OR NEW.assessment_date NOT BETWEEN period.starts_on AND period.ends_on THEN
        RAISE EXCEPTION 'Escopo ou política inválidos na avaliação complementar.' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'assessment_instruments' THEN
        IF NOT p.instruments THEN
            RAISE EXCEPTION 'Instrumentos desligados na política.' USING ERRCODE = '23514';
        END IF;
    ELSE
        SELECT e.inep_stage_code INTO enrollment_code FROM student_enrollments e
         JOIN school_classes c ON c.id = NEW.school_class_id
         WHERE e.id = NEW.student_enrollment_id AND e.school_class_id = c.id
            AND e.school_id = c.school_id AND e.school_year_id = c.school_year_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Matrícula fora do escopo da avaliação.' USING ERRCODE = '23514';
        END IF;
        IF class_code IS NULL OR class_code IN (22, 23, 56) THEN
            class_code := enrollment_code;
        END IF;
        expected_group := CASE
            WHEN class_code IN (1,2,3) THEN 'infant'
            WHEN class_code IN (14,15,16,17,18) THEN 'early'
            WHEN class_code IN (19,20,21,41) THEN 'late'
            WHEN class_code IN (67,69,70,71,72,73,74) THEN 'eja'
            ELSE NULL END;
        IF expected_group IS DISTINCT FROM NEW.stage_group
            OR (NEW.grade IS NOT NULL AND (NEW.grade > p.maximum OR NEW.grade <> round(NEW.grade, p.decimals)))
            OR (NEW.kind = 'parallel' AND NOT p.parallel_recovery)
            OR (NEW.kind = 'final' AND (NOT p.final_recovery OR period.number <> (SELECT max(number) FROM academic_periods WHERE school_year_id = year_id))) THEN
            RAISE EXCEPTION 'Nota ou modalidade incompatível com a política.' USING ERRCODE = '23514';
        END IF;
        IF NEW.kind = 'instrument' THEN
            SELECT * INTO instrument FROM assessment_instruments WHERE id = NEW.assessment_instrument_id;
            IF NOT p.instruments OR instrument.school_class_id IS DISTINCT FROM NEW.school_class_id
                OR instrument.academic_period_id IS DISTINCT FROM NEW.academic_period_id
                OR instrument.curricular_component_id IS DISTINCT FROM NEW.curricular_component_id
                OR instrument.stage_group IS DISTINCT FROM NEW.stage_group
                OR instrument.assessment_date IS DISTINCT FROM NEW.assessment_date THEN
                RAISE EXCEPTION 'Instrumento fora do escopo da tentativa.' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER assessment_instruments_scope_guard BEFORE INSERT OR UPDATE ON assessment_instruments
FOR EACH ROW EXECUTE FUNCTION guard_assessment_supplemental();
CREATE TRIGGER assessment_attempts_scope_guard BEFORE INSERT ON assessment_attempts
FOR EACH ROW EXECUTE FUNCTION guard_assessment_supplemental();

CREATE FUNCTION assessment_attempt_immutable() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    RAISE EXCEPTION 'Tentativas de avaliação são preservadas; registre outra revisão.' USING ERRCODE = '23514';
END;
$guard$;
CREATE TRIGGER assessment_attempts_immutable_update BEFORE UPDATE ON assessment_attempts
FOR EACH ROW EXECUTE FUNCTION assessment_attempt_immutable();
SQL);
    }

    public function down(): void
    {
        // Não apagar avaliações ou tentativas registradas.
        throw new RuntimeException('Migração aditiva de avaliações: preserve registros e versões.');
    }
};
