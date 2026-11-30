<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
-- Contagem real de aulas por componente, período e janela do vínculo.
-- Dados legados continuam nulos, sem reconstrução por calendário ou carga.
ALTER TABLE grade_entries
    ADD COLUMN attendance_lessons integer,
    ADD COLUMN attendance_from date,
    ADD COLUMN attendance_to date,
    ADD CONSTRAINT grade_entries_component_frequency_chk CHECK (
        (attendance_lessons IS NULL AND attendance_from IS NULL AND attendance_to IS NULL)
        OR (attendance_lessons IS NOT NULL AND attendance_lessons BETWEEN 0 AND 32767 AND attendance_from IS NOT NULL
            AND attendance_to IS NOT NULL AND attendance_from <= attendance_to
            AND absences IS NOT NULL AND absences BETWEEN 0 AND attendance_lessons)
    );

CREATE FUNCTION mark_component_frequency_review() RETURNS trigger LANGUAGE plpgsql AS $frequency$
BEGIN
    IF (TG_OP = 'INSERT' AND NEW.attendance_lessons IS NOT NULL)
        OR (TG_OP = 'UPDATE' AND
            (NEW.attendance_lessons IS DISTINCT FROM OLD.attendance_lessons
             OR NEW.attendance_from IS DISTINCT FROM OLD.attendance_from
             OR NEW.attendance_to IS DISTINCT FROM OLD.attendance_to
             OR (NEW.absences IS DISTINCT FROM OLD.absences AND NEW.attendance_lessons IS NOT NULL))) THEN
        UPDATE student_final_results SET assessment_needs_review = true
        WHERE student_enrollment_id = NEW.student_enrollment_id AND school_class_id = NEW.school_class_id
            AND NOT assessment_needs_review;
    END IF;
    RETURN NEW;
END;
$frequency$;
CREATE TRIGGER grade_entries_component_frequency_review AFTER INSERT OR UPDATE ON grade_entries
    FOR EACH ROW EXECUTE FUNCTION mark_component_frequency_review();

CREATE TABLE curriculum_matrices (
    id uuid PRIMARY KEY,
    school_year_id uuid NOT NULL REFERENCES school_years(id) ON DELETE RESTRICT,
    inep_stage_code integer NOT NULL CHECK (inep_stage_code IN (14,15,16,17,18,19,20,21,41,69,70,72,73)),
    version integer NOT NULL CHECK (version >= 1),
    components jsonb NOT NULL CHECK (jsonb_typeof(components) = 'array' AND jsonb_array_length(components) > 0),
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL,
    reason varchar(500),
    UNIQUE (school_year_id, inep_stage_code, version),
    CHECK (version = 1 OR (reason IS NOT NULL AND length(btrim(reason)) >= 10))
);

CREATE FUNCTION validate_curriculum_matrix() RETURNS trigger LANGUAGE plpgsql AS $matrix$
BEGIN
    PERFORM 1 FROM school_years WHERE id = NEW.school_year_id FOR UPDATE;
    IF NEW.version <> COALESCE((SELECT max(version) FROM curriculum_matrices
        WHERE school_year_id = NEW.school_year_id AND inep_stage_code = NEW.inep_stage_code), 0) + 1 THEN
        RAISE EXCEPTION 'Versão da matriz fora da sequência.' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (
        SELECT 1 FROM jsonb_array_elements(NEW.components) AS item
        WHERE jsonb_typeof(item) <> 'object'
        OR item->>'component_id' IS NULL OR item->>'name' IS NULL
        OR jsonb_typeof(item->'hours') IS DISTINCT FROM 'number'
        OR (item->>'hours')::numeric <= 0
        OR (item->>'hours')::numeric > 9999
        OR (item->>'hours')::numeric <> round((item->>'hours')::numeric, 2)
        OR NOT EXISTS (SELECT 1 FROM curricular_components c WHERE c.id::text = item->>'component_id' AND c.name = item->>'name')
    ) OR (SELECT count(DISTINCT item->>'component_id') FROM jsonb_array_elements(NEW.components) AS item)
        <> jsonb_array_length(NEW.components) THEN
        RAISE EXCEPTION 'Componentes da matriz curricular inválidos.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$matrix$;

CREATE FUNCTION protect_curriculum_matrix() RETURNS trigger LANGUAGE plpgsql AS $matrix$
BEGIN
    RAISE EXCEPTION 'Versão de matriz curricular imutável; registre uma nova versão.' USING ERRCODE = '23514';
END;
$matrix$;

CREATE TRIGGER curriculum_matrix_validate BEFORE INSERT ON curriculum_matrices
    FOR EACH ROW EXECUTE FUNCTION validate_curriculum_matrix();
CREATE TRIGGER curriculum_matrix_immutable BEFORE UPDATE OR DELETE ON curriculum_matrices
    FOR EACH STATEMENT EXECUTE FUNCTION protect_curriculum_matrix();
SQL);
    }

    public function down(): void
    {
        if (DB::connection('tenant')->table('curriculum_matrices')->exists()
            || DB::connection('tenant')->table('grade_entries')->whereNotNull('attendance_lessons')->exists()) {
            throw new RuntimeException('Preserve as versões das matrizes curriculares.');
        }
        DB::connection('tenant')->unprepared(<<<'SQL'
DROP TRIGGER grade_entries_component_frequency_review ON grade_entries;
DROP FUNCTION mark_component_frequency_review();
ALTER TABLE grade_entries DROP CONSTRAINT grade_entries_component_frequency_chk,
    DROP COLUMN attendance_lessons, DROP COLUMN attendance_from, DROP COLUMN attendance_to;
DROP TABLE curriculum_matrices;
DROP FUNCTION validate_curriculum_matrix();
DROP FUNCTION protect_curriculum_matrix();
SQL);
    }
};
