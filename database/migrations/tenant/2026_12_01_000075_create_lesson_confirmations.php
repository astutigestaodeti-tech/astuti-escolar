<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE class_teacher_assignments ADD COLUMN curricular_component_id uuid
    REFERENCES curricular_components(id) ON DELETE RESTRICT;
CREATE UNIQUE INDEX class_teachers_open_component_unique
    ON class_teacher_assignments (school_class_id, staff_member_id, curricular_component_id)
    WHERE ends_on IS NULL AND curricular_component_id IS NOT NULL;

-- Cada lançamento ou conferência acrescenta uma revisão. A revisão vigente
-- é a de maior versão da turma, data e componente; replay usa qualquer versão.
CREATE TABLE lesson_confirmations (
    id uuid PRIMARY KEY,
    school_class_id uuid NOT NULL REFERENCES school_classes(id) ON DELETE RESTRICT,
    lesson_date date NOT NULL,
    curricular_component_id uuid NOT NULL REFERENCES curricular_components(id) ON DELETE RESTRICT,
    lesson_record_id uuid REFERENCES lesson_records(id) ON DELETE RESTRICT,
    given_count smallint NOT NULL CHECK (given_count BETWEEN 0 AND 24),
    not_given_count smallint NOT NULL CHECK (not_given_count BETWEEN 0 AND 24),
    not_given_reason varchar(24),
    replacement_date date,
    replacement_count smallint NOT NULL DEFAULT 0,
    teacher_assignment_id uuid REFERENCES class_teacher_assignments(id) ON DELETE RESTRICT,
    taught_by uuid REFERENCES staff_members(id) ON DELETE RESTRICT,
    recorded_by uuid NOT NULL,
    version integer NOT NULL CHECK (version >= 1),
    operation_id uuid NOT NULL UNIQUE,
    request_sha256 char(64) NOT NULL CHECK (request_sha256 ~ '^[0-9a-f]{64}$'),
    review_state varchar(12) NOT NULL CHECK (review_state IN ('pending', 'confirmed')),
    reviewed_by uuid,
    reviewed_at timestamptz,
    closed_period_correction_by uuid,
    correction_reason varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (school_class_id, lesson_date, curricular_component_id, version),
    CHECK (given_count + not_given_count <= 24),
    CHECK ((not_given_count = 0 AND not_given_reason IS NULL)
        OR (not_given_count > 0 AND not_given_reason IS NOT NULL
            AND not_given_reason IN ('teacher_absence', 'school_activity', 'external_event', 'other'))),
    CHECK ((replacement_date IS NULL AND replacement_count = 0)
        OR (replacement_date IS NOT NULL AND replacement_date < lesson_date AND replacement_count BETWEEN 1 AND given_count)),
    CHECK ((given_count = 0 AND teacher_assignment_id IS NULL AND taught_by IS NULL)
        OR (given_count > 0 AND teacher_assignment_id IS NOT NULL AND taught_by IS NOT NULL AND lesson_record_id IS NOT NULL)),
    CHECK ((reviewed_by IS NULL AND reviewed_at IS NULL)
        OR (review_state = 'confirmed' AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)),
    CHECK (closed_period_correction_by IS NULL
        OR (closed_period_correction_by = recorded_by AND correction_reason IS NOT NULL
            AND length(btrim(correction_reason)) BETWEEN 10 AND 500))
);
CREATE INDEX lesson_confirmations_replacement_idx
    ON lesson_confirmations (school_class_id, curricular_component_id, replacement_date)
    WHERE replacement_date IS NOT NULL;

CREATE FUNCTION validate_lesson_confirmation() RETURNS trigger LANGUAGE plpgsql AS $confirmation$
DECLARE
    class_year uuid;
    class_school uuid;
    year_start date;
    year_end date;
    year_closed timestamptz;
    period_closed boolean;
    previous_row lesson_confirmations%ROWTYPE;
    same_facts boolean;
    origin_count integer;
BEGIN
    -- Mesma ordem de locks do diário. Serializa revisões e reposições da turma.
    SELECT school_year_id, school_id INTO class_year, class_school
        FROM school_classes WHERE id = NEW.school_class_id AND status = 'active' FOR UPDATE;
    SELECT start_date, end_date INTO year_start, year_end
        FROM school_years WHERE id = class_year FOR SHARE;
    IF year_start IS NULL OR year_end IS NULL OR NEW.lesson_date NOT BETWEEN year_start AND year_end
        OR NEW.lesson_date > (now() AT TIME ZONE 'America/Sao_Paulo')::date THEN
        RAISE EXCEPTION 'Data de confirmação fora do ano letivo.' USING ERRCODE = '23514';
    END IF;
    PERFORM 1 FROM academic_periods WHERE school_year_id = class_year
        AND NEW.lesson_date BETWEEN starts_on AND ends_on ORDER BY number FOR SHARE;
    SELECT EXISTS (SELECT 1 FROM academic_periods WHERE school_year_id = class_year
        AND NEW.lesson_date BETWEEN starts_on AND ends_on AND closed_at IS NOT NULL) INTO period_closed;
    SELECT closed_at INTO year_closed FROM class_year_closures
        WHERE school_class_id = NEW.school_class_id FOR UPDATE;
    IF year_closed IS NOT NULL THEN
        RAISE EXCEPTION 'Ano letivo da turma fechado.' USING ERRCODE = '23514';
    END IF;
    -- O banco municipal não autentica usuários da plataforma nem o 2FA:
    -- a aplicação autoriza a correção e o banco exige os metadados explícitos.
    IF period_closed AND NEW.closed_period_correction_by IS NULL THEN
        RAISE EXCEPTION 'Período fechado: correção autorizada e justificada necessária.' USING ERRCODE = '23514';
    END IF;
    IF NOT period_closed AND NEW.closed_period_correction_by IS NOT NULL THEN
        RAISE EXCEPTION 'Correção de período fechado não se aplica.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO previous_row FROM lesson_confirmations
        WHERE school_class_id = NEW.school_class_id AND lesson_date = NEW.lesson_date
            AND curricular_component_id = NEW.curricular_component_id
        ORDER BY version DESC LIMIT 1;
    IF NEW.version <> COALESCE(previous_row.version, 0) + 1 THEN
        RAISE EXCEPTION 'Versão de confirmação desatualizada.' USING ERRCODE = '23514';
    END IF;
    same_facts := previous_row.version IS NOT NULL AND
        ROW(NEW.given_count, NEW.not_given_count, NEW.not_given_reason, NEW.replacement_date,
            NEW.replacement_count, NEW.teacher_assignment_id, NEW.taught_by)
        IS NOT DISTINCT FROM
        ROW(previous_row.given_count, previous_row.not_given_count, previous_row.not_given_reason,
            previous_row.replacement_date, previous_row.replacement_count, previous_row.teacher_assignment_id,
            previous_row.taught_by);
    -- Não se pode criar uma conferência já aprovada nem reaproveitar a
    -- aprovação anterior para quantidades ou docentes diferentes.
    IF NEW.reviewed_by IS NOT NULL AND (
        NOT same_facts OR NOT (
            (previous_row.review_state = 'pending' AND NEW.reviewed_by = NEW.recorded_by)
            OR (previous_row.review_state = 'confirmed'
                AND previous_row.reviewed_by IS NOT NULL
                AND NEW.reviewed_by = previous_row.reviewed_by AND NEW.reviewed_at = previous_row.reviewed_at)
        )
    ) THEN
        RAISE EXCEPTION 'Conferência deve aprovar revisão pendente ou preservar aprovação anterior.' USING ERRCODE = '23514';
    END IF;
    IF same_facts AND previous_row.review_state = 'pending' AND NEW.review_state = 'confirmed' AND NEW.reviewed_by IS NULL THEN
        RAISE EXCEPTION 'Revisão pendente exige conferência.' USING ERRCODE = '23514';
    END IF;
    IF NEW.lesson_record_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM lesson_records WHERE id = NEW.lesson_record_id
            AND school_class_id = NEW.school_class_id AND lesson_date = NEW.lesson_date
            AND curricular_component_id = NEW.curricular_component_id
    ) THEN
        RAISE EXCEPTION 'Conteúdo não corresponde à confirmação.' USING ERRCODE = '23514';
    END IF;
    IF NEW.given_count > 0 THEN
        PERFORM 1 FROM class_teacher_assignments AS a JOIN staff_members AS s ON s.id = a.staff_member_id
            WHERE a.id = NEW.teacher_assignment_id AND a.school_class_id = NEW.school_class_id
                AND a.curricular_component_id = NEW.curricular_component_id AND a.staff_member_id = NEW.taught_by
                AND s.school_id = class_school AND s.role = 'teacher'
                AND a.starts_on <= NEW.lesson_date AND (a.ends_on IS NULL OR a.ends_on >= NEW.lesson_date)
            FOR SHARE OF a, s;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Docente sem atribuição do componente na data.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NEW.replacement_date IS NOT NULL THEN
        SELECT not_given_count INTO origin_count FROM lesson_confirmations
            WHERE school_class_id = NEW.school_class_id AND lesson_date = NEW.replacement_date
                AND curricular_component_id = NEW.curricular_component_id
            ORDER BY version DESC LIMIT 1;
        IF origin_count IS NULL OR origin_count = 0 OR origin_count <> NEW.replacement_count THEN
            RAISE EXCEPTION 'Reposição deve corresponder a todas as aulas não dadas da data original.' USING ERRCODE = '23514';
        END IF;
        IF EXISTS (
            SELECT 1 FROM (
                SELECT DISTINCT ON (lesson_date) lesson_date, replacement_date
                FROM lesson_confirmations WHERE school_class_id = NEW.school_class_id
                    AND curricular_component_id = NEW.curricular_component_id
                ORDER BY lesson_date, version DESC
            ) AS current_rows WHERE replacement_date = NEW.replacement_date AND lesson_date <> NEW.lesson_date
        ) THEN
            RAISE EXCEPTION 'Data original já possui reposição.' USING ERRCODE = '23514';
        END IF;
        IF NEW.review_state = 'confirmed' AND NEW.reviewed_by IS NULL THEN
            RAISE EXCEPTION 'Reposição exige conferência da direção.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF EXISTS (
        SELECT 1 FROM (
            SELECT DISTINCT ON (lesson_date) lesson_date, replacement_date, replacement_count
            FROM lesson_confirmations WHERE school_class_id = NEW.school_class_id
                AND curricular_component_id = NEW.curricular_component_id
            ORDER BY lesson_date, version DESC
        ) AS current_rows WHERE replacement_date = NEW.lesson_date AND replacement_count <> NEW.not_given_count
    ) THEN
        RAISE EXCEPTION 'Confira a reposição vinculada antes de alterar a quantidade não dada.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$confirmation$;

CREATE FUNCTION protect_lesson_confirmation() RETURNS trigger LANGUAGE plpgsql AS $confirmation$
BEGIN
    RAISE EXCEPTION 'Confirmação imutável; registre nova revisão.' USING ERRCODE = '23514';
END;
$confirmation$;

CREATE TRIGGER lesson_confirmation_validate BEFORE INSERT ON lesson_confirmations
    FOR EACH ROW EXECUTE FUNCTION validate_lesson_confirmation();
CREATE TRIGGER lesson_confirmation_immutable BEFORE UPDATE OR DELETE ON lesson_confirmations
    FOR EACH STATEMENT EXECUTE FUNCTION protect_lesson_confirmation();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve as revisões das confirmações de aulas.');
    }
};
