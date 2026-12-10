<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE assessment_launch_windows (
    id uuid PRIMARY KEY,
    school_year_id uuid NOT NULL REFERENCES school_years(id) ON DELETE RESTRICT,
    academic_period_id uuid NOT NULL REFERENCES academic_periods(id) ON DELETE RESTRICT,
    school_id uuid REFERENCES schools(id) ON DELETE RESTRICT,
    stage_group varchar(12) CHECK (stage_group IN ('infant','early','late','eja')),
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid UNIQUE REFERENCES assessment_launch_windows(id) ON DELETE RESTRICT,
    opens_on date NOT NULL,
    closes_on date NOT NULL,
    year_starts_on date NOT NULL,
    year_ends_on date NOT NULL,
    recorded_by uuid NOT NULL,
    reason varchar(500) NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 500),
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK (isfinite(opens_on) AND isfinite(closes_on) AND opens_on <= closes_on
        AND opens_on >= year_starts_on AND closes_on <= year_ends_on),
    CHECK ((revision = 1) = (previous_version_id IS NULL)),
    UNIQUE NULLS NOT DISTINCT (school_year_id, academic_period_id, school_id, stage_group, revision)
);
COMMENT ON TABLE assessment_launch_windows IS 'Histórico imutável. A cabeça única de cada escopo é a maior revisão; predecessor único e sequência protegida pelo trigger.';
CREATE FUNCTION protect_assessment_launch_window() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    y record;
    prior record;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Janela de lançamento imutável.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO y FROM school_years WHERE id = NEW.school_year_id FOR SHARE;
    IF y.id IS NULL OR y.deleted_at IS NOT NULL OR y.status = 'completed'
       OR y.start_date IS NULL OR y.end_date IS NULL THEN
        RAISE EXCEPTION 'Ano letivo indisponível.' USING ERRCODE = '23514';
    END IF;
    PERFORM 1 FROM academic_periods WHERE id = NEW.academic_period_id AND school_year_id = y.id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Período fora do ano letivo.' USING ERRCODE = '23514';
    END IF;
    -- Ordem: ano, período, trava de janelas. Mesma chave do serviço.
    PERFORM pg_advisory_xact_lock(729101940010209094);
    IF NEW.school_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL
    ) THEN
        RAISE EXCEPTION 'Escola indisponível.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO prior FROM assessment_launch_windows
        WHERE school_year_id = NEW.school_year_id AND academic_period_id = NEW.academic_period_id
          AND school_id IS NOT DISTINCT FROM NEW.school_id AND stage_group IS NOT DISTINCT FROM NEW.stage_group
        ORDER BY revision DESC LIMIT 1;
    IF (prior.id IS NULL AND NEW.revision <> 1) OR
        (prior.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior.id OR NEW.revision::bigint <> prior.revision::bigint + 1)) THEN
        RAISE EXCEPTION 'Revisão da janela desatualizada.' USING ERRCODE = '23514';
    END IF;
    NEW.year_starts_on := y.start_date;
    NEW.year_ends_on := y.end_date;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER assessment_launch_window_protect BEFORE INSERT OR UPDATE OR DELETE ON assessment_launch_windows
FOR EACH ROW EXECUTE FUNCTION protect_assessment_launch_window();

CREATE FUNCTION guard_assessment_launch_year() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM assessment_launch_windows w WHERE w.school_year_id = NEW.id
        AND (NEW.start_date IS NULL OR NEW.end_date IS NULL OR w.opens_on < NEW.start_date OR w.closes_on > NEW.end_date)) THEN
        RAISE EXCEPTION 'Datas do ano letivo incompatíveis com janelas preservadas.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER assessment_launch_year_guard BEFORE UPDATE OF start_date, end_date ON school_years
FOR EACH ROW EXECUTE FUNCTION guard_assessment_launch_year();

-- Uma resolução, também reutilizada na agregação da navegação. Não filtrar
-- por data antes de escolher a cabeça: uma exceção fechada prevalece.
CREATE FUNCTION assessment_launch_window_for(p_year uuid, p_period uuid, p_school uuid, p_stage varchar)
RETURNS SETOF assessment_launch_windows LANGUAGE sql STABLE AS $$
    SELECT w.* FROM assessment_launch_windows w
    WHERE w.school_year_id = p_year AND w.academic_period_id = p_period
      AND (w.school_id IS NULL OR w.school_id = p_school)
      AND (w.stage_group IS NULL OR w.stage_group = p_stage)
    ORDER BY (w.school_id IS NOT NULL) DESC, (w.stage_group IS NOT NULL) DESC, w.revision DESC
    LIMIT 1
$$;
REVOKE ALL ON TABLE assessment_launch_windows FROM PUBLIC;
REVOKE INSERT (id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, year_starts_on, year_ends_on, recorded_by, reason, recorded_at), UPDATE (id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, year_starts_on, year_ends_on, recorded_by, reason, recorded_at) ON assessment_launch_windows FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE assessment_launch_windows FROM astuti_aplicacao;
        REVOKE INSERT (id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, year_starts_on, year_ends_on, recorded_by, reason, recorded_at), UPDATE (id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, year_starts_on, year_ends_on, recorded_by, reason, recorded_at) ON assessment_launch_windows FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, recorded_by, reason)
            ON assessment_launch_windows TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE assessment_launch_windows IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM assessment_launch_windows) THEN
        RAISE EXCEPTION 'Janelas de lançamento existentes: preserve o histórico.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TRIGGER assessment_launch_year_guard ON school_years;
DROP FUNCTION guard_assessment_launch_year();
DROP FUNCTION assessment_launch_window_for(uuid, uuid, uuid, varchar);
DROP TABLE assessment_launch_windows;
DROP FUNCTION protect_assessment_launch_window();
SQL);
    }
};
