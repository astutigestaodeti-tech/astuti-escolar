<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
-- S06: somente planejamento pedagógico, independente do estado cadastral.
-- Duas cadeias por vínculo: 1 estudo de caso, 2 PEI.
CREATE FUNCTION special_education_pedagogical_text_ok(value text) RETURNS boolean
LANGUAGE sql IMMUTABLE STRICT AS $$
    SELECT length(value) BETWEEN 3 AND 500
        AND value !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
        AND position(chr(8232) in value) = 0 AND position(chr(8233) in value) = 0
        AND value !~* '\m(cid|icd|diagn[oó]stic[oa]s?|laudos?|medica[mç][a-záéíóúãõç]*|medicamentos?|rem[eé]dios?|prescri[çc][aã]o|receitu[aá]rios?|cl[ií]nic[oa]s?|patologias?|doen[çc]as?|autismo|autista|tea|tdah|transtornos?|terapias?|psiqui[aá]tric[oa]s?)\M'
        -- Código no formato CID (letra maiúscula + dois dígitos), sensível a caixa
        -- para não recusar textos comuns como "de 5 a 10 palavras".
        AND value !~ '\m[A-Z][0-9]{2}([.,][0-9A-Z]{1,4})?\M'
        AND value !~* '\m[0-9]+([.,][0-9]+)?[[:space:]]*(mg|mcg|ml|µg)\M'
$$;

CREATE TABLE special_education_pedagogical_versions (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    kind smallint NOT NULL,
    revision integer NOT NULL,
    previous_version_id uuid,
    status varchar(10) NOT NULL,
    valid_from date NOT NULL,
    review_due_on date NOT NULL,
    review_interval_days smallint NOT NULL,
    barriers varchar(500) NOT NULL,
    accessibility_resources varchar(500) NOT NULL,
    objectives varchar(500) NOT NULL,
    strategies varchar(500) NOT NULL,
    aee_teacher_participated boolean NOT NULL,
    regular_teacher_participated boolean NOT NULL,
    coordination_participated boolean NOT NULL,
    family_informed boolean NOT NULL,
    closed_on date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    CONSTRAINT special_pedagogical_scope_fk FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT special_pedagogical_version_scope UNIQUE (id, enrollment_id, school_id, school_year_id, kind),
    CONSTRAINT special_pedagogical_previous_fk FOREIGN KEY (previous_version_id, enrollment_id, school_id, school_year_id, kind)
        REFERENCES special_education_pedagogical_versions (id, enrollment_id, school_id, school_year_id, kind) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT special_pedagogical_revision_unique UNIQUE (enrollment_id, school_id, school_year_id, kind, revision),
    CONSTRAINT special_pedagogical_successor_unique UNIQUE (previous_version_id),
    CONSTRAINT special_pedagogical_kind_check CHECK (kind IN (1, 2)),
    CONSTRAINT special_pedagogical_revision_check CHECK (revision > 0 AND ((revision = 1) = (previous_version_id IS NULL))),
    CONSTRAINT special_pedagogical_status_check CHECK (status IN ('draft', 'active', 'closed') AND ((status = 'closed') = (closed_on IS NOT NULL))),
    CONSTRAINT special_pedagogical_review_check CHECK (review_interval_days BETWEEN 1 AND 365
        AND review_due_on = valid_from + review_interval_days),
    CONSTRAINT special_pedagogical_text_check CHECK (
        special_education_pedagogical_text_ok(barriers)
        AND special_education_pedagogical_text_ok(accessibility_resources)
        AND special_education_pedagogical_text_ok(objectives)
        AND special_education_pedagogical_text_ok(strategies)
    ),
    -- Participação é registro humano por função, não assinatura ou consentimento.
    -- Família ciente pode ser false; não condicionar vigência ao aceite familiar.
    CONSTRAINT special_pedagogical_participation_check CHECK (status <> 'active'
        OR (coordination_participated AND (aee_teacher_participated OR regular_teacher_participated)))
);
CREATE INDEX special_pedagogical_effective_lookup ON special_education_pedagogical_versions
    (enrollment_id, school_id, school_year_id, kind, valid_from, revision DESC) WHERE status <> 'draft';
COMMENT ON TABLE special_education_pedagogical_versions IS
    'S06: estudo de caso e PEI pedagógicos internos provisórios para PAEE; não comprovam diagnóstico, atendimento ou elegibilidade. Rascunho não interrompe a versão vigente. Nenhum plano é requisito para direitos.';
COMMENT ON COLUMN special_education_pedagogical_versions.family_informed IS
    'Ciência informada por operador; false significa não registrada, não recusa ou falta de consentimento. Sem nome, assinatura ou contato.';
COMMENT ON COLUMN special_education_pedagogical_versions.review_due_on IS
    'Data prevista, não encerramento automático nem prova de revisão realizada.';

CREATE FUNCTION protect_special_pedagogical_version() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    initial_entry record;
    entry record;
    person record;
    school_year record;
    prior special_education_pedagogical_versions%ROWTYPE;
    effective special_education_pedagogical_versions%ROWTYPE;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Versões pedagógicas são imutáveis.' USING ERRCODE = '23514';
    END IF;
    -- PEI bigint reservado; mesma ordem do serviço, antes dos pais.
    PERFORM pg_advisory_xact_lock(5784109560776097793);
    SELECT student_id, school_id, school_year_id INTO initial_entry FROM student_enrollments WHERE id = NEW.enrollment_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Vínculo inexistente.' USING ERRCODE = '23503';
    END IF;
    SELECT id, status, start_date, end_date, deleted_at INTO school_year FROM school_years
        WHERE id = initial_entry.school_year_id FOR SHARE;
    SELECT id, deleted_at INTO person FROM students WHERE id = initial_entry.student_id FOR UPDATE;
    SELECT id, student_id, school_id, school_year_id, status, started_at, ended_at, deleted_at INTO entry
        FROM student_enrollments WHERE id = NEW.enrollment_id FOR UPDATE;
    IF entry.id IS NULL OR person.id IS NULL OR school_year.id IS NULL
        OR entry.student_id IS DISTINCT FROM initial_entry.student_id
        OR entry.school_id IS DISTINCT FROM NEW.school_id OR entry.school_year_id IS DISTINCT FROM NEW.school_year_id
        OR entry.school_id IS DISTINCT FROM initial_entry.school_id OR entry.school_year_id IS DISTINCT FROM initial_entry.school_year_id THEN
        RAISE EXCEPTION 'Escopo pedagógico divergente.' USING ERRCODE = '23503';
    END IF;

    SELECT * INTO prior FROM special_education_pedagogical_versions
        WHERE enrollment_id = NEW.enrollment_id AND school_id = NEW.school_id
          AND school_year_id = NEW.school_year_id AND kind = NEW.kind ORDER BY revision DESC LIMIT 1;
    SELECT * INTO effective FROM special_education_pedagogical_versions
        WHERE enrollment_id = NEW.enrollment_id AND school_id = NEW.school_id
          AND school_year_id = NEW.school_year_id AND kind = NEW.kind AND status <> 'draft' ORDER BY revision DESC LIMIT 1;
    IF prior.id IS NULL THEN
        IF NEW.revision <> 1 OR NEW.previous_version_id IS NOT NULL OR NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'Cadeia pedagógica nasce em rascunho.' USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.previous_version_id IS DISTINCT FROM prior.id OR NEW.revision::bigint <> prior.revision::bigint + 1
        OR (NEW.status = 'active' AND prior.status <> 'draft')
        OR (NEW.status = 'closed' AND prior.status = 'closed') THEN
        RAISE EXCEPTION 'Revisão pedagógica divergente ou transição inválida.' USING ERRCODE = '23514';
    END IF;

    IF NEW.status IN ('active', 'closed') THEN
        -- A publicação e o encerramento copiam exatamente o conteúdo do
        -- rascunho/cabeça. Qualquer revisão de conteúdo exige novo rascunho.
        IF prior.id IS NULL OR
            (to_jsonb(NEW) - ARRAY['id','revision','previous_version_id','status','closed_on','recorded_by','recorded_at'])
            IS DISTINCT FROM
            (to_jsonb(prior) - ARRAY['id','revision','previous_version_id','status','closed_on','recorded_by','recorded_at']) THEN
            RAISE EXCEPTION 'Transição não pode modificar conteúdo pedagógico.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NEW.status <> 'closed' THEN
        IF entry.status <> 'active' OR entry.deleted_at IS NOT NULL OR entry.ended_at IS NOT NULL
            OR person.deleted_at IS NOT NULL OR school_year.status = 'completed' OR school_year.deleted_at IS NOT NULL
            OR entry.started_at IS NULL OR school_year.start_date IS NULL OR school_year.end_date IS NULL
            OR NEW.valid_from < entry.started_at OR NEW.valid_from < school_year.start_date
            OR NEW.review_due_on > school_year.end_date
            OR EXISTS (SELECT 1 FROM enrollment_transfer_links WHERE source_enrollment_id = entry.id)
            OR NOT EXISTS (SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL) THEN
            RAISE EXCEPTION 'Plano fora do vínculo ou ano letivo disponível.' USING ERRCODE = '23514';
        END IF;
        IF effective.id IS NOT NULL -- Parênteses: em PL/pgSQL o THEN do CASE seria lido como o do IF.
            AND NEW.valid_from < (CASE WHEN effective.status = 'closed' THEN effective.closed_on ELSE effective.valid_from END) THEN
            RAISE EXCEPTION 'Vigência pedagógica não pode retroceder.' USING ERRCODE = '23514';
        END IF;
    ELSE
        IF school_year.end_date IS NULL OR entry.started_at IS NULL OR NEW.closed_on < entry.started_at
            OR NEW.closed_on > school_year.end_date + 1
            OR (entry.ended_at IS NOT NULL AND NEW.closed_on > entry.ended_at)
            OR (effective.id IS NOT NULL AND NEW.closed_on < CASE WHEN effective.status = 'closed' THEN effective.closed_on ELSE effective.valid_from END) THEN
            RAISE EXCEPTION 'Encerramento pedagógico fora da vigência.' USING ERRCODE = '23514';
        END IF;
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER special_pedagogical_version_protect BEFORE INSERT OR UPDATE OR DELETE ON special_education_pedagogical_versions
FOR EACH ROW EXECUTE FUNCTION protect_special_pedagogical_version();

REVOKE ALL ON TABLE special_education_pedagogical_versions FROM PUBLIC;
REVOKE INSERT (id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at), UPDATE (id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at) ON special_education_pedagogical_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE special_education_pedagogical_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at), UPDATE (id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at) ON special_education_pedagogical_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by) ON special_education_pedagogical_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE special_education_pedagogical_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM special_education_pedagogical_versions) THEN
        RAISE EXCEPTION 'Versões pedagógicas existentes: preserve os dados antes de reverter a 000088.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE special_education_pedagogical_versions;
DROP FUNCTION protect_special_pedagogical_version();
DROP FUNCTION special_education_pedagogical_text_ok(text);
SQL);
    }
};
