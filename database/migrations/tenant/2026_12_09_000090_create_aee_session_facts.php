<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE aee_offer_versions (
    id uuid PRIMARY KEY,
    offer_id uuid NOT NULL,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    active boolean NOT NULL,
    staff_member_id uuid NOT NULL REFERENCES staff_members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    function_code smallint NOT NULL CHECK (function_code = 1),
    space_code smallint NOT NULL CHECK (space_code IN (1, 2)),
    weekday smallint NOT NULL CHECK (weekday BETWEEN 1 AND 7),
    start_minute smallint NOT NULL CHECK (start_minute BETWEEN 0 AND 1439),
    end_minute smallint NOT NULL CHECK (end_minute BETWEEN 1 AND 1440),
    valid_from date NOT NULL,
    valid_until date NOT NULL,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments(id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    UNIQUE (id, offer_id),
    UNIQUE (id, offer_id, enrollment_id, school_id, school_year_id),
    UNIQUE (offer_id, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (previous_version_id, offer_id, enrollment_id, school_id, school_year_id)
        REFERENCES aee_offer_versions(id, offer_id, enrollment_id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1 AND previous_version_id IS NULL AND id = offer_id AND active)
        OR (revision > 1 AND previous_version_id IS NOT NULL AND id <> offer_id)),
    CHECK (start_minute < end_minute),
    CHECK (isfinite(valid_from) AND isfinite(valid_until) AND valid_from < valid_until)
);
COMMENT ON COLUMN aee_offer_versions.function_code IS '1 professor AEE expressamente designado; não comprova formação ou atuação.';
COMMENT ON COLUMN aee_offer_versions.space_code IS '1 sala de recursos multifuncionais (SRM); 2 outro espaço pedagógico da própria escola.';
COMMENT ON COLUMN aee_offer_versions.weekday IS 'Dia ISO 1 segunda a 7 domingo; não infere calendário letivo.';
CREATE INDEX aee_offer_scope_cut ON aee_offer_versions(enrollment_id, offer_id, valid_from DESC, revision DESC);

CREATE TABLE aee_session_versions (
    id uuid PRIMARY KEY,
    offer_version_id uuid NOT NULL,
    offer_id uuid NOT NULL,
    session_on date NOT NULL CHECK (isfinite(session_on)),
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    outcome_code smallint NOT NULL CHECK (outcome_code IN (1, 2)),
    cancellation_code smallint,
    presence_code smallint,
    pedagogical_note varchar(250),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    FOREIGN KEY (offer_version_id, offer_id) REFERENCES aee_offer_versions(id, offer_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    UNIQUE (id, offer_id, session_on, offer_version_id),
    UNIQUE (offer_id, session_on, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (previous_version_id, offer_id, session_on, offer_version_id)
        REFERENCES aee_session_versions(id, offer_id, session_on, offer_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1) = (previous_version_id IS NULL)),
    CHECK ((outcome_code = 1 AND cancellation_code IS NULL AND presence_code IS NOT NULL AND presence_code IN (1, 2))
        OR (outcome_code = 2 AND cancellation_code IS NOT NULL AND cancellation_code IN (1, 2, 3, 4) AND presence_code IS NULL)),
    CHECK (pedagogical_note IS NULL OR (length(pedagogical_note) <= 250 AND special_education_pedagogical_text_ok(pedagogical_note)))
);
COMMENT ON COLUMN aee_session_versions.outcome_code IS '1 realizada; 2 cancelada.';
COMMENT ON COLUMN aee_session_versions.cancellation_code IS '1 falta do aluno; 2 ausência do professor AEE; 3 suspensão de aulas; 4 outro, sem complemento livre.';
COMMENT ON COLUMN aee_session_versions.presence_code IS '1 presente; 2 ausente. Explícito apenas na realização; cancelamento não gera presença.';
CREATE INDEX aee_session_day ON aee_session_versions(offer_id, session_on, revision DESC);

CREATE FUNCTION protect_aee_fact() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    offering aee_offer_versions%ROWTYPE;
    prior_offer aee_offer_versions%ROWTYPE;
    prior_session aee_session_versions%ROWTYPE;
    initial_entry record;
    entry record;
    person record;
    school_year record;
    day_on date;
    last_on date;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Fatos do AEE são imutáveis.' USING ERRCODE = '23514';
    END IF;
    PERFORM pg_advisory_xact_lock(4703241252160667649);
    IF TG_TABLE_NAME = 'aee_offer_versions' THEN
        offering := NEW;
        day_on := offering.valid_from;
        last_on := offering.valid_until;
    ELSE
        SELECT * INTO offering FROM aee_offer_versions WHERE id = NEW.offer_version_id AND offer_id = NEW.offer_id;
        day_on := NEW.session_on;
        last_on := day_on + 1;
    END IF;
    IF offering.id IS NULL THEN
        RAISE EXCEPTION 'Oferta inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT student_id, school_id, school_year_id INTO initial_entry FROM student_enrollments WHERE id = offering.enrollment_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Vínculo inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT id, start_date, end_date, status, deleted_at INTO school_year FROM school_years WHERE id = initial_entry.school_year_id FOR SHARE;
    SELECT id, deleted_at INTO person FROM students WHERE id = initial_entry.student_id FOR UPDATE;
    SELECT id, student_id, school_id, school_year_id, status, started_at, ended_at, deleted_at INTO entry
        FROM student_enrollments WHERE id = offering.enrollment_id FOR UPDATE;
    IF entry.id IS NULL OR person.id IS NULL OR school_year.id IS NULL
        OR entry.student_id IS DISTINCT FROM initial_entry.student_id
        OR entry.school_id IS DISTINCT FROM offering.school_id OR entry.school_year_id IS DISTINCT FROM offering.school_year_id
        OR entry.school_id IS DISTINCT FROM initial_entry.school_id OR entry.school_year_id IS DISTINCT FROM initial_entry.school_year_id THEN
        RAISE EXCEPTION 'Escopo AEE divergente.' USING ERRCODE = '23503';
    END IF;
    IF day_on IS NULL OR last_on IS NULL OR NOT isfinite(day_on) OR NOT isfinite(last_on)
        OR last_on <= day_on OR entry.started_at IS NULL OR day_on < entry.started_at
        OR school_year.start_date IS NULL OR school_year.end_date IS NULL
        OR day_on < school_year.start_date OR last_on > school_year.end_date + 1
        OR entry.status <> 'active' OR entry.ended_at IS NOT NULL OR entry.deleted_at IS NOT NULL
        OR person.deleted_at IS NOT NULL OR school_year.deleted_at IS NOT NULL OR school_year.status = 'completed'
        OR EXISTS (SELECT 1 FROM enrollment_transfer_links WHERE source_enrollment_id = entry.id)
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = offering.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Fato AEE fora da vigência do vínculo ou ano.' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'aee_offer_versions' THEN
        SELECT * INTO prior_offer FROM aee_offer_versions WHERE offer_id = offering.offer_id ORDER BY revision DESC LIMIT 1;
        IF (prior_offer.id IS NULL AND (offering.revision <> 1 OR offering.previous_version_id IS NOT NULL OR NOT offering.active))
            OR (prior_offer.id IS NOT NULL AND (offering.previous_version_id IS DISTINCT FROM prior_offer.id
                OR offering.revision::bigint <> prior_offer.revision::bigint + 1 OR day_on < prior_offer.valid_from
                OR offering.enrollment_id IS DISTINCT FROM prior_offer.enrollment_id
                OR offering.school_id IS DISTINCT FROM prior_offer.school_id OR offering.school_year_id IS DISTINCT FROM prior_offer.school_year_id)) THEN
            RAISE EXCEPTION 'Revisão de oferta divergente.' USING ERRCODE = '23514';
        END IF;
        IF NOT offering.active AND (prior_offer.id IS NULL OR NOT prior_offer.active
            OR offering.staff_member_id IS DISTINCT FROM prior_offer.staff_member_id
            OR offering.function_code IS DISTINCT FROM prior_offer.function_code
            OR offering.space_code IS DISTINCT FROM prior_offer.space_code OR offering.weekday IS DISTINCT FROM prior_offer.weekday
            OR offering.start_minute IS DISTINCT FROM prior_offer.start_minute OR offering.end_minute IS DISTINCT FROM prior_offer.end_minute
            OR offering.valid_until IS DISTINCT FROM prior_offer.valid_until) THEN
            RAISE EXCEPTION 'Encerramento deve preservar a oferta anterior.' USING ERRCODE = '23514';
        END IF;
        IF EXISTS (SELECT 1 FROM aee_session_versions WHERE offer_id = offering.offer_id AND session_on >= day_on) THEN
            RAISE EXCEPTION 'Revisão afetaria sessão registrada.' USING ERRCODE = '23514';
        END IF;
    ELSE
        IF NOT offering.active OR day_on < offering.valid_from OR day_on >= offering.valid_until
            OR EXTRACT(ISODOW FROM day_on) <> offering.weekday
            OR EXISTS (SELECT 1 FROM aee_offer_versions o WHERE o.offer_id = offering.offer_id
                AND o.revision > offering.revision AND o.valid_from <= day_on) THEN
            RAISE EXCEPTION 'Oferta não aplicável no dia da sessão.' USING ERRCODE = '23514';
        END IF;
        SELECT * INTO prior_session FROM aee_session_versions WHERE offer_id = offering.offer_id AND session_on = day_on ORDER BY revision DESC LIMIT 1;
        IF (prior_session.id IS NULL AND (NEW.revision <> 1 OR NEW.previous_version_id IS NOT NULL))
            OR (prior_session.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior_session.id
                OR NEW.revision::bigint <> prior_session.revision::bigint + 1
                OR NEW.offer_version_id IS DISTINCT FROM prior_session.offer_version_id)) THEN
            RAISE EXCEPTION 'Revisão de sessão divergente.' USING ERRCODE = '23514';
        END IF;
    END IF;
    -- Cancelamento e encerramento não exigem que o professor ainda esteja ativo.
    IF (TG_TABLE_NAME = 'aee_offer_versions' AND offering.active)
        OR (TG_TABLE_NAME = 'aee_session_versions' AND (to_jsonb(NEW)->>'outcome_code')::integer = 1) THEN
        PERFORM 1 FROM staff_members WHERE id = offering.staff_member_id AND school_id = offering.school_id
            AND role = 'teacher' AND status = 'active' AND deleted_at IS NULL FOR SHARE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Professor não disponível na escola.' USING ERRCODE = '23514';
        END IF;
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER aee_offer_protect BEFORE INSERT OR UPDATE OR DELETE ON aee_offer_versions
FOR EACH ROW EXECUTE FUNCTION protect_aee_fact();
CREATE TRIGGER aee_session_protect BEFORE INSERT OR UPDATE OR DELETE ON aee_session_versions
FOR EACH ROW EXECUTE FUNCTION protect_aee_fact();

REVOKE ALL ON TABLE aee_offer_versions FROM PUBLIC;
REVOKE INSERT (id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by, recorded_at) ON aee_offer_versions FROM PUBLIC;
REVOKE ALL ON TABLE aee_session_versions FROM PUBLIC;
REVOKE INSERT (id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by, recorded_at), UPDATE (id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by, recorded_at) ON aee_session_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE aee_offer_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by, recorded_at) ON aee_offer_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by) ON aee_offer_versions TO astuti_aplicacao;
        REVOKE ALL ON TABLE aee_session_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by, recorded_at), UPDATE (id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by, recorded_at) ON aee_session_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by) ON aee_session_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE aee_session_versions, aee_offer_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM aee_offer_versions) OR EXISTS (SELECT 1 FROM aee_session_versions) THEN
        RAISE EXCEPTION 'Fatos AEE existentes: preserve os dados antes de reverter a 000090.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE aee_session_versions, aee_offer_versions;
DROP FUNCTION protect_aee_fact();
-- A função special_education_pedagogical_text_ok pertence à 000088.
SQL);
    }
};
