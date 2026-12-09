<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
-- S07: necessidade é declaração funcional humana; não inferir por diagnóstico.
-- btree_gist já existe desde 000079.
CREATE TABLE school_support_needs (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    function_code smallint NOT NULL CHECK (function_code BETWEEN 1 AND 5),
    valid_from date NOT NULL,
    valid_until date NOT NULL,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    CONSTRAINT school_support_need_scope_fk FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT school_support_need_dates CHECK (isfinite(valid_from) AND isfinite(valid_until) AND valid_until > valid_from),
    CONSTRAINT school_support_need_overlap EXCLUDE USING gist
        (enrollment_id WITH =, function_code WITH =, daterange(valid_from, valid_until, '[)') WITH &&)
);
COMMENT ON COLUMN school_support_needs.function_code IS
    '1 higiene; 2 alimentação; 3 locomoção; 4 comunicação; 5 organização da rotina. Sem exclusividade ou condição clínica.';

CREATE TABLE school_support_decisions (
    id uuid PRIMARY KEY,
    need_id uuid NOT NULL REFERENCES school_support_needs(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    decision_code smallint NOT NULL CHECK (decision_code IN (1, 2, 3)),
    effective_on date NOT NULL CHECK (isfinite(effective_on)),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (id, need_id),
    UNIQUE (need_id, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (previous_version_id, need_id) REFERENCES school_support_decisions(id, need_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1) = (previous_version_id IS NULL))
);
COMMENT ON COLUMN school_support_decisions.decision_code IS
    '1 em avaliação; 2 apoio definido; 3 apoio não definido nesta decisão. Nunca negativa de direito.';

CREATE TABLE school_support_assignments (
    id uuid PRIMARY KEY,
    need_id uuid NOT NULL REFERENCES school_support_needs(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    decision_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    staff_member_id uuid REFERENCES staff_members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    valid_from date NOT NULL,
    valid_until date NOT NULL,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (id, need_id),
    UNIQUE (need_id, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (decision_id, need_id) REFERENCES school_support_decisions(id, need_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    FOREIGN KEY (previous_version_id, need_id) REFERENCES school_support_assignments(id, need_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1) = (previous_version_id IS NULL)),
    CHECK (isfinite(valid_from) AND isfinite(valid_until) AND valid_until > valid_from)
);
COMMENT ON COLUMN school_support_assignments.staff_member_id IS
    'Profissional do cadastro existente; NULL é retirada explícita da escala. Não prova presença nem dedicação exclusiva.';

CREATE TABLE school_support_absences (
    id uuid PRIMARY KEY,
    assignment_id uuid NOT NULL REFERENCES school_support_assignments(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    staff_member_id uuid NOT NULL REFERENCES staff_members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    school_id uuid NOT NULL REFERENCES schools(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    absent_on date NOT NULL CHECK (isfinite(absent_on)),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (school_id, staff_member_id, absent_on)
);
CREATE TABLE school_support_substitutions (
    id uuid PRIMARY KEY,
    assignment_id uuid NOT NULL REFERENCES school_support_assignments(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    absence_id uuid NOT NULL REFERENCES school_support_absences(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    substitute_staff_member_id uuid NOT NULL REFERENCES staff_members(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    service_on date NOT NULL CHECK (isfinite(service_on)),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid,
    UNIQUE (id, assignment_id, service_on),
    UNIQUE (assignment_id, service_on, revision),
    UNIQUE (previous_version_id),
    FOREIGN KEY (previous_version_id, assignment_id, service_on)
        REFERENCES school_support_substitutions(id, assignment_id, service_on) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK ((revision = 1) = (previous_version_id IS NULL))
);
CREATE INDEX school_support_decision_cut ON school_support_decisions(need_id, effective_on DESC, revision DESC);
CREATE INDEX school_support_assignment_cut ON school_support_assignments(need_id, valid_from DESC, revision DESC);
CREATE INDEX school_support_absence_assignment ON school_support_absences(assignment_id);
CREATE INDEX school_support_substitute_absence ON school_support_substitutions(absence_id);

-- Um único protocolo por tenant para DML direto e serviço:
-- trava consultiva, ano compartilhado, pessoa, vínculo, versões, profissional.
CREATE FUNCTION protect_school_support_fact() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    need school_support_needs%ROWTYPE;
    assignment school_support_assignments%ROWTYPE;
    decision school_support_decisions%ROWTYPE;
    absence school_support_absences%ROWTYPE;
    initial_entry record;
    entry record;
    person record;
    school_year record;
    prior record;
    day_on date;
    last_on date;
    staff_id uuid;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Fatos de apoio são imutáveis.' USING ERRCODE = '23514';
    END IF;
    PERFORM pg_advisory_xact_lock(5782979262822744065);
    IF TG_TABLE_NAME = 'school_support_needs' THEN
        need := NEW;
        day_on := NEW.valid_from;
        last_on := NEW.valid_until;
    ELSIF TG_TABLE_NAME IN ('school_support_decisions', 'school_support_assignments') THEN
        SELECT * INTO need FROM school_support_needs WHERE id = NEW.need_id;
        IF TG_TABLE_NAME = 'school_support_decisions' THEN
            day_on := NEW.effective_on;
            last_on := day_on + 1;
        ELSE
            day_on := NEW.valid_from;
            last_on := NEW.valid_until;
            staff_id := NEW.staff_member_id;
        END IF;
    ELSE
        SELECT * INTO assignment FROM school_support_assignments WHERE id = NEW.assignment_id;
        SELECT * INTO need FROM school_support_needs WHERE id = assignment.need_id;
        IF TG_TABLE_NAME = 'school_support_absences' THEN
            day_on := NEW.absent_on;
        ELSE
            day_on := NEW.service_on;
            staff_id := NEW.substitute_staff_member_id;
        END IF;
        last_on := day_on + 1;
    END IF;
    IF need.id IS NULL THEN
        RAISE EXCEPTION 'Necessidade de apoio inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT student_id, school_id, school_year_id INTO initial_entry FROM student_enrollments WHERE id = need.enrollment_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Vínculo inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT id, start_date, end_date, status, deleted_at INTO school_year FROM school_years WHERE id = initial_entry.school_year_id FOR SHARE;
    SELECT id, deleted_at INTO person FROM students WHERE id = initial_entry.student_id FOR UPDATE;
    SELECT id, student_id, school_id, school_year_id, status, started_at, ended_at, deleted_at INTO entry
        FROM student_enrollments WHERE id = need.enrollment_id FOR UPDATE;
    IF entry.id IS NULL OR person.id IS NULL OR school_year.id IS NULL
        OR entry.student_id IS DISTINCT FROM initial_entry.student_id
        OR entry.school_id IS DISTINCT FROM need.school_id OR entry.school_year_id IS DISTINCT FROM need.school_year_id
        OR entry.school_id IS DISTINCT FROM initial_entry.school_id OR entry.school_year_id IS DISTINCT FROM initial_entry.school_year_id THEN
        RAISE EXCEPTION 'Escopo de apoio divergente.' USING ERRCODE = '23503';
    END IF;
    IF day_on IS NULL OR last_on IS NULL OR NOT isfinite(day_on) OR NOT isfinite(last_on)
        OR last_on <= day_on OR day_on < need.valid_from OR last_on > need.valid_until
        OR entry.started_at IS NULL OR day_on < entry.started_at
        OR school_year.start_date IS NULL OR school_year.end_date IS NULL
        OR day_on < school_year.start_date OR last_on > school_year.end_date + 1
        OR entry.status <> 'active' OR entry.ended_at IS NOT NULL OR entry.deleted_at IS NOT NULL
        OR person.deleted_at IS NOT NULL OR school_year.deleted_at IS NOT NULL OR school_year.status = 'completed'
        OR EXISTS (SELECT 1 FROM enrollment_transfer_links WHERE source_enrollment_id = entry.id)
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = need.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Apoio fora da vigência do vínculo ou ano.' USING ERRCODE = '23514';
    END IF;

    IF TG_TABLE_NAME = 'school_support_decisions' THEN
        SELECT id, revision, effective_on AS starts INTO prior FROM school_support_decisions
            WHERE need_id = need.id ORDER BY revision DESC LIMIT 1;
        IF (prior.id IS NULL AND (NEW.revision <> 1 OR NEW.previous_version_id IS NOT NULL))
            OR (prior.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior.id
                OR NEW.revision::bigint <> prior.revision::bigint + 1 OR day_on < prior.starts)) THEN
            RAISE EXCEPTION 'Revisão de decisão divergente.' USING ERRCODE = '23514';
        END IF;
    ELSIF TG_TABLE_NAME = 'school_support_assignments' THEN
        SELECT * INTO decision FROM school_support_decisions WHERE need_id = need.id AND effective_on <= day_on
            ORDER BY effective_on DESC, revision DESC LIMIT 1;
        IF decision.id IS DISTINCT FROM NEW.decision_id OR decision.decision_code IS DISTINCT FROM 2 THEN
            RAISE EXCEPTION 'Atribuição exige decisão de apoio aplicável.' USING ERRCODE = '23514';
        END IF;
        SELECT id, revision, valid_from AS starts INTO prior FROM school_support_assignments
            WHERE need_id = need.id ORDER BY revision DESC LIMIT 1;
        IF (prior.id IS NULL AND (NEW.revision <> 1 OR NEW.previous_version_id IS NOT NULL))
            OR (prior.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior.id
                OR NEW.revision::bigint <> prior.revision::bigint + 1 OR day_on < prior.starts)) THEN
            RAISE EXCEPTION 'Revisão de atribuição divergente.' USING ERRCODE = '23514';
        END IF;
    ELSIF TG_TABLE_NAME IN ('school_support_absences', 'school_support_substitutions') THEN
        SELECT * INTO decision FROM school_support_decisions WHERE need_id = need.id AND effective_on <= day_on
            ORDER BY effective_on DESC, revision DESC LIMIT 1;
        IF assignment.id IS NULL OR assignment.staff_member_id IS NULL OR assignment.valid_from > day_on
            OR assignment.valid_until <= day_on OR decision.id IS DISTINCT FROM assignment.decision_id
            OR decision.decision_code IS DISTINCT FROM 2
            OR EXISTS (SELECT 1 FROM school_support_assignments a WHERE a.need_id = need.id
                AND a.revision > assignment.revision AND a.valid_from <= day_on) THEN
            RAISE EXCEPTION 'Atribuição não aplicável neste dia.' USING ERRCODE = '23514';
        END IF;
        IF TG_TABLE_NAME = 'school_support_absences' THEN
            IF NEW.school_id IS DISTINCT FROM need.school_id
                OR (NEW.staff_member_id IS DISTINCT FROM assignment.staff_member_id
                    AND NEW.staff_member_id IS DISTINCT FROM (
                        SELECT substitute_staff_member_id FROM school_support_substitutions
                        WHERE assignment_id = assignment.id AND service_on = day_on ORDER BY revision DESC LIMIT 1
                    )) THEN
                RAISE EXCEPTION 'Ausência com escopo divergente.' USING ERRCODE = '23514';
            END IF;
        ELSE
            SELECT id, revision INTO prior FROM school_support_substitutions
                WHERE assignment_id = assignment.id AND service_on = day_on ORDER BY revision DESC LIMIT 1;
            IF (prior.id IS NULL AND (NEW.revision <> 1 OR NEW.previous_version_id IS NOT NULL))
                OR (prior.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior.id
                    OR NEW.revision::bigint <> prior.revision::bigint + 1)) THEN
                RAISE EXCEPTION 'Revisão de substituição divergente.' USING ERRCODE = '23514';
            END IF;
            SELECT * INTO absence FROM school_support_absences WHERE id = NEW.absence_id;
            IF absence.id IS NULL OR absence.staff_member_id IS DISTINCT FROM assignment.staff_member_id
                OR absence.school_id IS DISTINCT FROM need.school_id OR absence.absent_on IS DISTINCT FROM day_on
                OR staff_id = assignment.staff_member_id
                OR EXISTS (SELECT 1 FROM school_support_absences a WHERE a.school_id = need.school_id
                    AND a.staff_member_id = staff_id AND a.absent_on = day_on) THEN
                RAISE EXCEPTION 'Substituição exige ausência registrada e outro profissional disponível.' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    IF staff_id IS NOT NULL THEN
        PERFORM 1 FROM staff_members WHERE id = staff_id AND school_id = need.school_id
            AND status = 'active' AND deleted_at IS NULL FOR SHARE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Profissional não disponível na escola.' USING ERRCODE = '23514';
        END IF;
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;

CREATE TRIGGER school_support_need_protect BEFORE INSERT OR UPDATE OR DELETE ON school_support_needs
FOR EACH ROW EXECUTE FUNCTION protect_school_support_fact();
CREATE TRIGGER school_support_decision_protect BEFORE INSERT OR UPDATE OR DELETE ON school_support_decisions
FOR EACH ROW EXECUTE FUNCTION protect_school_support_fact();
CREATE TRIGGER school_support_assignment_protect BEFORE INSERT OR UPDATE OR DELETE ON school_support_assignments
FOR EACH ROW EXECUTE FUNCTION protect_school_support_fact();
CREATE TRIGGER school_support_absence_protect BEFORE INSERT OR UPDATE OR DELETE ON school_support_absences
FOR EACH ROW EXECUTE FUNCTION protect_school_support_fact();
CREATE TRIGGER school_support_substitution_protect BEFORE INSERT OR UPDATE OR DELETE ON school_support_substitutions
FOR EACH ROW EXECUTE FUNCTION protect_school_support_fact();

REVOKE ALL ON TABLE school_support_needs FROM PUBLIC;
REVOKE INSERT (id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by, recorded_at) ON school_support_needs FROM PUBLIC;
REVOKE ALL ON TABLE school_support_decisions FROM PUBLIC;
REVOKE INSERT (id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by, recorded_at), UPDATE (id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by, recorded_at) ON school_support_decisions FROM PUBLIC;
REVOKE ALL ON TABLE school_support_assignments FROM PUBLIC;
REVOKE INSERT (id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by, recorded_at) ON school_support_assignments FROM PUBLIC;
REVOKE ALL ON TABLE school_support_absences FROM PUBLIC;
REVOKE INSERT (id, assignment_id, staff_member_id, school_id, absent_on, recorded_by, recorded_at), UPDATE (id, assignment_id, staff_member_id, school_id, absent_on, recorded_by, recorded_at) ON school_support_absences FROM PUBLIC;
REVOKE ALL ON TABLE school_support_substitutions FROM PUBLIC;
REVOKE INSERT (id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by, recorded_at), UPDATE (id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by, recorded_at) ON school_support_substitutions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE school_support_needs FROM astuti_aplicacao;
        REVOKE INSERT (id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by, recorded_at) ON school_support_needs FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by) ON school_support_needs TO astuti_aplicacao;
        REVOKE ALL ON TABLE school_support_decisions FROM astuti_aplicacao;
        REVOKE INSERT (id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by, recorded_at), UPDATE (id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by, recorded_at) ON school_support_decisions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by) ON school_support_decisions TO astuti_aplicacao;
        REVOKE ALL ON TABLE school_support_assignments FROM astuti_aplicacao;
        REVOKE INSERT (id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by, recorded_at), UPDATE (id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by, recorded_at) ON school_support_assignments FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by) ON school_support_assignments TO astuti_aplicacao;
        REVOKE ALL ON TABLE school_support_absences FROM astuti_aplicacao;
        REVOKE INSERT (id, assignment_id, staff_member_id, school_id, absent_on, recorded_by, recorded_at), UPDATE (id, assignment_id, staff_member_id, school_id, absent_on, recorded_by, recorded_at) ON school_support_absences FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, assignment_id, staff_member_id, school_id, absent_on, recorded_by) ON school_support_absences TO astuti_aplicacao;
        REVOKE ALL ON TABLE school_support_substitutions FROM astuti_aplicacao;
        REVOKE INSERT (id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by, recorded_at), UPDATE (id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by, recorded_at) ON school_support_substitutions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by) ON school_support_substitutions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE school_support_substitutions, school_support_absences, school_support_assignments, school_support_decisions, school_support_needs IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM school_support_needs)
        OR EXISTS (SELECT 1 FROM school_support_decisions)
        OR EXISTS (SELECT 1 FROM school_support_assignments)
        OR EXISTS (SELECT 1 FROM school_support_absences)
        OR EXISTS (SELECT 1 FROM school_support_substitutions) THEN
        RAISE EXCEPTION 'Fatos de apoio existentes: preserve os dados antes de reverter a 000089.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE school_support_substitutions, school_support_absences, school_support_assignments, school_support_decisions, school_support_needs;
DROP FUNCTION protect_school_support_fact();
SQL);
    }
};
