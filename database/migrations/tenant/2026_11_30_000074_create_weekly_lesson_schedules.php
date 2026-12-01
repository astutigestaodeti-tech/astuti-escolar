<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE school_calendar_days ADD COLUMN follows_weekday smallint;
ALTER TABLE school_calendar_days ADD CONSTRAINT school_calendar_follows_weekday_check
    CHECK (follows_weekday IS NULL OR (kind = 'extra_school_day' AND follows_weekday BETWEEN 1 AND 7));

CREATE TABLE weekly_lesson_schedules (
    id uuid PRIMARY KEY,
    school_class_id uuid NOT NULL REFERENCES school_classes(id) ON DELETE RESTRICT,
    curriculum_matrix_id uuid NOT NULL REFERENCES curriculum_matrices(id) ON DELETE RESTRICT,
    version integer NOT NULL CHECK (version >= 1),
    starts_on date NOT NULL,
    ends_on date NOT NULL CHECK (ends_on >= starts_on),
    lesson_minutes smallint NOT NULL CHECK (lesson_minutes BETWEEN 1 AND 1440),
    weekly_counts jsonb NOT NULL CHECK (jsonb_typeof(weekly_counts) = 'object' AND weekly_counts <> '{}'::jsonb),
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    reason varchar(500),
    UNIQUE (school_class_id, version),
    UNIQUE (school_class_id, starts_on),
    CHECK (version = 1 OR (reason IS NOT NULL AND length(btrim(reason)) >= 10))
);

-- Cada versão é imutável. A vigência efetiva termina no menor valor
-- entre ends_on e a véspera do início da versão seguinte.
CREATE FUNCTION validate_weekly_lesson_schedule() RETURNS trigger LANGUAGE plpgsql AS $schedule$
DECLARE
    class_year uuid;
    class_stage integer;
    year_start date;
    year_end date;
    previous_version integer;
    previous_start date;
    matrix_components jsonb;
    component record;
    day_index integer;
    total_minutes integer;
    today_local date := (now() AT TIME ZONE 'America/Sao_Paulo')::date;
BEGIN
    SELECT school_year_id INTO class_year FROM school_classes
        WHERE id = NEW.school_class_id AND status = 'active' FOR UPDATE;
    SELECT start_date, end_date INTO year_start, year_end FROM school_years
        WHERE id = class_year FOR SHARE;
    SELECT inep_stage_code INTO class_stage FROM school_class_census
        WHERE school_class_id = NEW.school_class_id;
    IF year_start IS NULL OR year_end IS NULL OR NEW.starts_on < year_start
        OR NEW.ends_on > year_end
        OR EXISTS (SELECT 1 FROM class_year_closures WHERE school_class_id = NEW.school_class_id AND closed_at IS NOT NULL)
        OR EXISTS (SELECT 1 FROM academic_periods WHERE school_year_id = class_year
            AND closed_at IS NOT NULL AND ends_on >= NEW.starts_on AND starts_on <= NEW.ends_on) THEN
        RAISE EXCEPTION 'Vigência fora do ano aberto ou em período fechado.' USING ERRCODE = '23514';
    END IF;
    SELECT version, starts_on INTO previous_version, previous_start FROM weekly_lesson_schedules
        WHERE school_class_id = NEW.school_class_id ORDER BY version DESC LIMIT 1;
    IF NEW.version <> COALESCE(previous_version, 0) + 1 OR
        (previous_version IS NOT NULL AND (NEW.starts_on <= previous_start OR NEW.starts_on < today_local)) THEN
        RAISE EXCEPTION 'Nova vigência deve ser posterior à anterior e começar a partir de hoje.' USING ERRCODE = '23514';
    END IF;
    IF NEW.version = 1 AND NEW.starts_on < today_local
        AND (NEW.reason IS NULL OR length(btrim(NEW.reason)) < 10) THEN
        RAISE EXCEPTION 'Justifique a primeira vigência retroativa com pelo menos 10 caracteres.' USING ERRCODE = '23514';
    END IF;
    SELECT components INTO matrix_components FROM curriculum_matrices
        WHERE id = NEW.curriculum_matrix_id AND school_year_id = class_year
            AND inep_stage_code = class_stage AND inep_stage_code IN (19,20,21,41,69,70,72,73);
    IF matrix_components IS NULL OR EXISTS (
        SELECT 1 FROM jsonb_array_elements(matrix_components) AS item
        WHERE NOT (NEW.weekly_counts ? (item->>'component_id'))
    ) OR EXISTS (
        SELECT 1 FROM jsonb_object_keys(NEW.weekly_counts) AS component_id
        WHERE NOT EXISTS (SELECT 1 FROM jsonb_array_elements(matrix_components) AS item
            WHERE item->>'component_id' = component_id)
    ) THEN
        RAISE EXCEPTION 'Componentes devem corresponder à matriz da turma.' USING ERRCODE = '23514';
    END IF;
    FOR component IN SELECT * FROM jsonb_each(NEW.weekly_counts) LOOP
        IF jsonb_typeof(component.value) <> 'array' THEN
            RAISE EXCEPTION 'Grade semanal inválida.' USING ERRCODE = '23514';
        END IF;
        IF jsonb_array_length(component.value) <> 7 OR EXISTS (
            SELECT 1 FROM jsonb_array_elements(component.value) AS quantity
            WHERE jsonb_typeof(quantity) <> 'number' OR quantity::text !~ '^(0|[1-9]|1[0-9]|2[0-4])$'
        ) THEN
            RAISE EXCEPTION 'Informe sete quantidades inteiras de 0 a 24.' USING ERRCODE = '23514';
        END IF;
    END LOOP;
    FOR day_index IN 0..6 LOOP
        SELECT sum((value->>day_index)::integer) * NEW.lesson_minutes INTO total_minutes
            FROM jsonb_each(NEW.weekly_counts);
        IF total_minutes > 1440 THEN
            RAISE EXCEPTION 'Duração diária superior a 24 horas.' USING ERRCODE = '23514';
        END IF;
    END LOOP;
    RETURN NEW;
END;
$schedule$;

CREATE FUNCTION protect_weekly_lesson_schedule() RETURNS trigger LANGUAGE plpgsql AS $schedule$
BEGIN
    RAISE EXCEPTION 'Grade imutável; registre nova vigência.' USING ERRCODE = '23514';
END;
$schedule$;

CREATE TRIGGER weekly_lesson_schedule_validate BEFORE INSERT ON weekly_lesson_schedules
    FOR EACH ROW EXECUTE FUNCTION validate_weekly_lesson_schedule();
CREATE TRIGGER weekly_lesson_schedule_immutable BEFORE UPDATE OR DELETE ON weekly_lesson_schedules
    FOR EACH STATEMENT EXECUTE FUNCTION protect_weekly_lesson_schedule();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve as vigências das grades semanais.');
    }
};
