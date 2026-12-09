<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE active_search_episode_events (
    id uuid PRIMARY KEY,
    episode_id uuid NOT NULL,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    event_code smallint NOT NULL CHECK (event_code BETWEEN 1 AND 8),
    event_on date NOT NULL CHECK (isfinite(event_on)),
    responsible_user_id uuid NOT NULL,
    next_action_code smallint,
    due_on date,
    closure_code smallint,
    return_evidence jsonb,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments(id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    UNIQUE (id, episode_id, enrollment_id, school_id, school_year_id),
    UNIQUE (episode_id, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (previous_version_id, episode_id, enrollment_id, school_id, school_year_id)
        REFERENCES active_search_episode_events(id, episode_id, enrollment_id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1 AND previous_version_id IS NULL AND id = episode_id AND event_code = 1)
        OR (revision > 1 AND previous_version_id IS NOT NULL AND id <> episode_id AND event_code <> 1)),
    CHECK ((event_code = 6 AND closure_code IS NOT NULL AND closure_code IN (1, 2, 3)
            AND next_action_code IS NULL AND due_on IS NULL)
        OR (event_code <> 6 AND closure_code IS NULL AND next_action_code IS NOT NULL
            AND next_action_code BETWEEN 1 AND 7 AND due_on IS NOT NULL AND isfinite(due_on)
            AND due_on BETWEEN event_on + 1 AND event_on + 30)),
    CHECK ((event_code = 5 OR (event_code = 6 AND closure_code = 1)) = (return_evidence IS NOT NULL)),
    CHECK (return_evidence IS NULL OR (jsonb_typeof(return_evidence) = 'array' AND jsonb_array_length(return_evidence) = 3))
);
COMMENT ON COLUMN active_search_episode_events.event_code IS '1 abertura; 2 contato tentado; 3 contato realizado; 4 encaminhamento humano; 5 retorno comprovado; 6 encerramento; 7 troca de responsável; 8 revisão de próxima ação/prazo.';
COMMENT ON COLUMN active_search_episode_events.closure_code IS '1 retorno comprovado; 2 transferência sem resolução; 3 término do vínculo sem resolução.';
COMMENT ON COLUMN active_search_episode_events.next_action_code IS '1 contatar; 2 tentar novamente; 3 avaliação escolar; 4 acompanhar encaminhamento; 5 conferir frequência; 6 revisar responsabilidade; 7 avaliar encerramento.';
CREATE INDEX active_search_episode_scope ON active_search_episode_events(enrollment_id, episode_id, revision DESC);

-- Retorno: últimas três datas letivas após abertura, calendário vigente na
-- conferência e alocação curricular comprovada na própria origem. Uma única
-- consulta SQL captura IDs e versões das chamadas, sem copiar pessoa/observação.
CREATE FUNCTION active_search_return_evidence(p_enrollment uuid, p_open date, p_cut date)
RETURNS jsonb LANGUAGE sql STABLE AS $$
WITH scope AS (
    SELECT e.id, e.student_id, e.school_id, e.school_year_id, e.started_at, y.start_date, y.end_date
    FROM student_enrollments e JOIN school_years y ON y.id = e.school_year_id
    JOIN students p ON p.id = e.student_id
    WHERE e.id = p_enrollment AND e.status = 'active' AND e.ended_at IS NULL
      AND e.deleted_at IS NULL AND p.deleted_at IS NULL AND y.deleted_at IS NULL
      AND y.status = 'active' AND e.started_at IS NOT NULL
      AND p_cut BETWEEN y.start_date AND y.end_date AND p_open < p_cut
      AND NOT EXISTS (SELECT 1 FROM enrollment_transfer_links t WHERE t.source_enrollment_id = e.id)
      AND EXISTS (SELECT 1 FROM school_calendar_days c WHERE c.school_year_id = e.school_year_id
          AND (c.school_id IS NULL OR c.school_id = e.school_id) AND c.date <= p_cut)
), days AS (
    SELECT g.day::date AS day
    FROM scope e CROSS JOIN LATERAL generate_series(
        GREATEST(p_open + 1, e.started_at, e.start_date)::timestamp, p_cut::timestamp, interval '1 day'
    ) g(day)
    WHERE NOT EXISTS (SELECT 1 FROM school_calendar_days c
        WHERE c.school_year_id = e.school_year_id AND (c.school_id IS NULL OR c.school_id = e.school_id)
          AND c.date = g.day::date AND c.kind IN ('holiday', 'recess', 'non_school_day'))
      AND (EXTRACT(ISODOW FROM g.day) <= 5 OR EXISTS (SELECT 1 FROM school_calendar_days c
        WHERE c.school_year_id = e.school_year_id AND (c.school_id IS NULL OR c.school_id = e.school_id)
          AND c.date = g.day::date AND c.kind = 'extra_school_day'))
    ORDER BY g.day DESC LIMIT 3
), proven AS (
    SELECT d.day, a.id AS allocation_id, s.id AS session_id, s.version AS session_version,
           m.id AS mark_id
    FROM scope e CROSS JOIN days d
    JOIN enrollment_class_allocations a ON a.enrollment_id = e.id
        AND a.school_id = e.school_id AND a.school_year_id = e.school_year_id
        AND a.valid_from <= d.day AND (a.valid_until IS NULL OR a.valid_until > d.day)
        AND a.class_type IN (6, 9)
    JOIN school_classes t ON t.id = a.school_class_id AND t.school_id = e.school_id
        AND t.school_year_id = e.school_year_id AND t.deleted_at IS NULL
    JOIN attendance_sessions s ON s.school_class_id = t.id AND s.attendance_date = d.day
    JOIN attendance_marks m ON m.attendance_session_id = s.id AND m.student_id = e.student_id AND m.status = 'present'
    WHERE NOT EXISTS (SELECT 1 FROM student_enrollments x WHERE x.student_id = e.student_id
        AND x.school_year_id = e.school_year_id AND x.id <> e.id AND x.deleted_at IS NULL
        AND x.started_at <= d.day AND (x.ended_at IS NULL OR x.ended_at > d.day))
      AND (SELECT count(*) FROM enrollment_class_allocations x WHERE x.enrollment_id = e.id
        AND x.valid_from <= d.day AND (x.valid_until IS NULL OR x.valid_until > d.day)) = 1
      AND (SELECT count(*) FROM attendance_marks mx JOIN attendance_sessions sx ON sx.id = mx.attendance_session_id
        JOIN school_classes tx ON tx.id = sx.school_class_id
        WHERE mx.student_id = e.student_id AND tx.school_year_id = e.school_year_id AND sx.attendance_date = d.day) = 1
)
SELECT CASE WHEN count(*) = 3 AND count(DISTINCT day) = 3 THEN
    jsonb_agg(jsonb_build_object('day', day, 'allocation_id', allocation_id, 'session_id', session_id,
        'session_version', session_version, 'mark_id', mark_id) ORDER BY day)
    ELSE NULL END
FROM proven;
$$;

CREATE FUNCTION protect_active_search_episode_event() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    initial_entry record;
    entry record;
    person record;
    school_year record;
    prior active_search_episode_events%ROWTYPE;
    opening active_search_episode_events%ROWTYPE;
    last_state smallint;
    transferred boolean;
    active_entry boolean;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Eventos de busca ativa são imutáveis.' USING ERRCODE = '23514';
    END IF;
    PERFORM pg_advisory_xact_lock(4779818126751563777);
    SELECT student_id, school_id, school_year_id INTO initial_entry FROM student_enrollments WHERE id = NEW.enrollment_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Vínculo inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT id, start_date, end_date, status, deleted_at INTO school_year FROM school_years WHERE id = initial_entry.school_year_id FOR SHARE;
    SELECT id, deleted_at INTO person FROM students WHERE id = initial_entry.student_id FOR UPDATE;
    SELECT id, student_id, school_id, school_year_id, status, started_at, ended_at, deleted_at INTO entry
        FROM student_enrollments WHERE id = NEW.enrollment_id FOR UPDATE;
    IF entry.id IS NULL OR person.id IS NULL OR school_year.id IS NULL
        OR entry.student_id IS DISTINCT FROM initial_entry.student_id
        OR entry.school_id IS DISTINCT FROM initial_entry.school_id OR entry.school_year_id IS DISTINCT FROM initial_entry.school_year_id
        OR entry.school_id IS DISTINCT FROM NEW.school_id OR entry.school_year_id IS DISTINCT FROM NEW.school_year_id THEN
        RAISE EXCEPTION 'Escopo divergente.' USING ERRCODE = '23503';
    END IF;
    IF entry.deleted_at IS NOT NULL OR person.deleted_at IS NOT NULL OR school_year.deleted_at IS NOT NULL
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Escopo indisponível.' USING ERRCODE = '23514';
    END IF;
    transferred := entry.status = 'transferred' OR EXISTS (
        SELECT 1 FROM enrollment_transfer_links WHERE source_enrollment_id = entry.id);
    active_entry := entry.status = 'active' AND entry.ended_at IS NULL AND NOT transferred
        AND school_year.status = 'active' AND entry.started_at IS NOT NULL
        AND NEW.event_on >= entry.started_at AND NEW.event_on BETWEEN school_year.start_date AND school_year.end_date;
    SELECT * INTO prior FROM active_search_episode_events WHERE episode_id = NEW.episode_id ORDER BY revision DESC LIMIT 1;
    IF NEW.event_code = 1 THEN
        IF NOT COALESCE(active_entry, false) OR prior.id IS NOT NULL OR EXISTS (
            SELECT 1 FROM (SELECT DISTINCT ON (episode_id) event_code FROM active_search_episode_events
                WHERE enrollment_id = NEW.enrollment_id ORDER BY episode_id, revision DESC) heads
            WHERE heads.event_code <> 6
        ) THEN
            RAISE EXCEPTION 'Abertura incompatível ou episódio em andamento.' USING ERRCODE = '23514';
        END IF;
    ELSE
        IF prior.id IS NULL OR prior.event_code = 6 OR NEW.previous_version_id IS DISTINCT FROM prior.id
            OR NEW.revision::bigint <> prior.revision::bigint + 1 OR NEW.event_on < prior.event_on
            OR NEW.enrollment_id IS DISTINCT FROM prior.enrollment_id OR NEW.school_id IS DISTINCT FROM prior.school_id
            OR NEW.school_year_id IS DISTINCT FROM prior.school_year_id THEN
            RAISE EXCEPTION 'Transição divergente.' USING ERRCODE = '23514';
        END IF;
        IF (NEW.event_code = 7 AND NEW.responsible_user_id IS NOT DISTINCT FROM prior.responsible_user_id)
            OR (NEW.event_code <> 7 AND NEW.responsible_user_id IS DISTINCT FROM prior.responsible_user_id) THEN
            RAISE EXCEPTION 'Substituição exige evento próprio.' USING ERRCODE = '23514';
        END IF;
        IF NEW.event_code = 6 AND NEW.closure_code IN (2, 3) THEN
            IF (NEW.closure_code = 2 AND NOT transferred)
                OR (NEW.closure_code = 3 AND (transferred OR entry.ended_at IS NULL OR entry.status = 'active'))
                OR (entry.ended_at IS NOT NULL AND NEW.event_on < entry.ended_at) THEN
                RAISE EXCEPTION 'Encerramento administrativo sem suporte cadastral.' USING ERRCODE = '23514';
            END IF;
        ELSIF NOT COALESCE(active_entry, false) THEN
            RAISE EXCEPTION 'Vínculo ou ano indisponível.' USING ERRCODE = '23514';
        END IF;
        SELECT event_code INTO last_state FROM active_search_episode_events
            WHERE episode_id = NEW.episode_id AND event_code BETWEEN 1 AND 6 ORDER BY revision DESC LIMIT 1;
        IF NEW.event_code = 6 AND NEW.closure_code = 1 AND last_state <> 5 THEN
            RAISE EXCEPTION 'Retorno comprovado exige evento anterior.' USING ERRCODE = '23514';
        END IF;
    END IF;
    NEW.return_evidence := NULL;
    IF NEW.event_code = 5 OR (NEW.event_code = 6 AND NEW.closure_code = 1) THEN
        SELECT * INTO opening FROM active_search_episode_events WHERE id = NEW.episode_id AND revision = 1;
        NEW.return_evidence := active_search_return_evidence(NEW.enrollment_id, opening.event_on, NEW.event_on);
        IF NEW.return_evidence IS NULL THEN
            RAISE EXCEPTION 'Retorno sem três presenças letivas posteriores à abertura.' USING ERRCODE = '23514';
        END IF;
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER active_search_episode_event_protect BEFORE INSERT OR UPDATE OR DELETE ON active_search_episode_events
FOR EACH ROW EXECUTE FUNCTION protect_active_search_episode_event();

REVOKE ALL ON TABLE active_search_episode_events FROM PUBLIC;
REVOKE INSERT (id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by, return_evidence, recorded_at), UPDATE (id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by, return_evidence, recorded_at) ON active_search_episode_events FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE active_search_episode_events FROM astuti_aplicacao;
        REVOKE INSERT (id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by, return_evidence, recorded_at), UPDATE (id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by, return_evidence, recorded_at) ON active_search_episode_events FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by) ON active_search_episode_events TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE active_search_episode_events IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM active_search_episode_events) THEN
        RAISE EXCEPTION 'Episódios existentes: preserve os fatos antes de reverter a 000091.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE active_search_episode_events;
DROP FUNCTION protect_active_search_episode_event();
DROP FUNCTION active_search_return_evidence(uuid, date, date);
SQL);
    }
};
