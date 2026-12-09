<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // A03/A04 (#273, #429): catálogo da rede, sem recodificar o legado.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE literacy_rubric_versions (
    id uuid PRIMARY KEY,
    version integer NOT NULL,
    status varchar(12) NOT NULL DEFAULT 'draft',
    created_by uuid NOT NULL,
    created_at timestamp with time zone NOT NULL,
    published_by uuid,
    published_at timestamp with time zone,
    CONSTRAINT literacy_rubric_version_number_check CHECK (version > 0),
    CONSTRAINT literacy_rubric_version_unique UNIQUE (version),
    CONSTRAINT literacy_rubric_version_status_check CHECK (status IN ('draft', 'published')),
    CONSTRAINT literacy_rubric_version_publication_check CHECK (
        (status = 'draft' AND published_by IS NULL AND published_at IS NULL)
        OR (status = 'published' AND published_by IS NOT NULL AND published_at IS NOT NULL)
    ),
    CONSTRAINT literacy_rubric_version_dates_check CHECK (published_at IS NULL OR published_at >= created_at)
);
COMMENT ON TABLE literacy_rubric_versions IS
    'Rubrica pedagógica interna provisória da rede municipal; não equivale ao ICA nem ao Saeb. Publicação não certifica validação metodológica.';

CREATE TABLE literacy_rubric_levels (
    rubric_version_id uuid NOT NULL,
    domain_code smallint NOT NULL,
    level_code smallint NOT NULL,
    label varchar(80) NOT NULL,
    description varchar(500) NOT NULL,
    CONSTRAINT literacy_rubric_levels_pkey PRIMARY KEY (rubric_version_id, domain_code, level_code),
    CONSTRAINT literacy_rubric_level_version_fk FOREIGN KEY (rubric_version_id)
        REFERENCES literacy_rubric_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_rubric_level_domain_check CHECK (domain_code IN (1, 2)),
    CONSTRAINT literacy_rubric_level_code_check CHECK (
        level_code >= 0 AND ((level_code = 0 AND label = 'Não observado') OR (level_code > 0 AND lower(label) <> lower('Não observado')))
    ),
    CONSTRAINT literacy_rubric_level_label_check CHECK (
        length(label) BETWEEN 3 AND 80 AND label !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
        AND position(chr(8232) in label) = 0 AND position(chr(8233) in label) = 0
    ),
    CONSTRAINT literacy_rubric_level_description_check CHECK (
        length(description) BETWEEN 3 AND 500 AND description !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
        AND position(chr(8232) in description) = 0 AND position(chr(8233) in description) = 0
    )
);
COMMENT ON COLUMN literacy_rubric_levels.domain_code IS '1 escrita; 2 leitura.';
COMMENT ON COLUMN literacy_rubric_levels.level_code IS 'Identificador categórico, nunca nota ou escala ordinal; 0 significa não observado em cada domínio.';
COMMENT ON COLUMN literacy_rubric_levels.description IS 'Critério pedagógico genérico, nunca dado individual de estudante, diagnóstico ou conteúdo clínico.';

CREATE FUNCTION protect_literacy_rubric_version() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Versões de rubrica não podem ser excluídas.' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status IS DISTINCT FROM 'draft' OR NEW.published_by IS NOT NULL OR NEW.published_at IS NOT NULL THEN
            RAISE EXCEPTION 'A rubrica nasce em rascunho.' USING ERRCODE = '23514';
        END IF;
        NEW.created_at := clock_timestamp();
        RETURN NEW;
    END IF;
    IF OLD.status IS DISTINCT FROM 'draft' OR NEW.status IS DISTINCT FROM 'published'
        OR NEW.published_by IS NULL OR NEW.published_at IS NOT NULL
        OR (to_jsonb(NEW) - 'status' - 'published_by' - 'published_at')
            IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'published_by' - 'published_at') THEN
        RAISE EXCEPTION 'A rubrica só admite a transição de rascunho para publicada.' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (
        SELECT 1 FROM (VALUES (1), (2)) AS domains(domain_code)
        WHERE NOT EXISTS (SELECT 1 FROM literacy_rubric_levels l
            WHERE l.rubric_version_id = OLD.id AND l.domain_code = domains.domain_code AND l.level_code = 0)
           OR NOT EXISTS (SELECT 1 FROM literacy_rubric_levels l
            WHERE l.rubric_version_id = OLD.id AND l.domain_code = domains.domain_code AND l.level_code > 0)
    ) THEN
        RAISE EXCEPTION 'Publicação exige não observado e pelo menos um nível observado por domínio.' USING ERRCODE = '23514';
    END IF;
    NEW.published_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER literacy_rubric_version_protect BEFORE INSERT OR UPDATE OR DELETE ON literacy_rubric_versions
FOR EACH ROW EXECUTE FUNCTION protect_literacy_rubric_version();

CREATE FUNCTION protect_literacy_rubric_level() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    parent_status varchar(12);
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Níveis de rubrica são imutáveis; crie outra versão.' USING ERRCODE = '23514';
    END IF;
    -- Mesmo lock de linha disputado pela publicação, inclusive em DML direto.
    SELECT status INTO parent_status FROM literacy_rubric_versions WHERE id = NEW.rubric_version_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Versão da rubrica inexistente.' USING ERRCODE = '23503';
    END IF;
    IF parent_status IS DISTINCT FROM 'draft' THEN
        RAISE EXCEPTION 'Somente rascunhos admitem novos níveis.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER literacy_rubric_level_protect BEFORE INSERT OR UPDATE OR DELETE ON literacy_rubric_levels
FOR EACH ROW EXECUTE FUNCTION protect_literacy_rubric_level();

-- A 000079 já fornece os índices únicos compostos de vínculo e turma.
CREATE UNIQUE INDEX literacy_observation_period_parent_scope ON academic_periods (id, school_year_id, number, kind);

CREATE TABLE literacy_observation_versions (
    id uuid PRIMARY KEY,
    observation_id uuid NOT NULL,
    revision integer NOT NULL,
    previous_version_id uuid,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    school_class_id uuid NOT NULL,
    academic_period_id uuid NOT NULL,
    term smallint NOT NULL,
    period_kind varchar(12) GENERATED ALWAYS AS ('bimestre'::varchar(12)) STORED,
    rubric_version_id uuid NOT NULL,
    observed_on date NOT NULL,
    writing_level_code smallint NOT NULL,
    reading_level_code smallint NOT NULL,
    writing_domain_code smallint GENERATED ALWAYS AS (1::smallint) STORED,
    reading_domain_code smallint GENERATED ALWAYS AS (2::smallint) STORED,
    revision_reason_code smallint,
    recorded_by uuid NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    CONSTRAINT literacy_observation_enrollment_scope_fk FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_class_scope_fk FOREIGN KEY (school_class_id, school_id, school_year_id)
        REFERENCES school_classes (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_period_scope_fk FOREIGN KEY (academic_period_id, school_year_id, term, period_kind)
        REFERENCES academic_periods (id, school_year_id, number, kind) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_rubric_fk FOREIGN KEY (rubric_version_id)
        REFERENCES literacy_rubric_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_writing_level_fk FOREIGN KEY (rubric_version_id, writing_domain_code, writing_level_code)
        REFERENCES literacy_rubric_levels (rubric_version_id, domain_code, level_code) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_reading_level_fk FOREIGN KEY (rubric_version_id, reading_domain_code, reading_level_code)
        REFERENCES literacy_rubric_levels (rubric_version_id, domain_code, level_code) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_root_fk FOREIGN KEY (observation_id)
        REFERENCES literacy_observation_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_previous_fk FOREIGN KEY (previous_version_id)
        REFERENCES literacy_observation_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT literacy_observation_term_check CHECK (term BETWEEN 1 AND 4),
    CONSTRAINT literacy_observation_revision_check CHECK (
        (revision = 1 AND id = observation_id AND previous_version_id IS NULL)
        OR (revision > 1 AND id <> observation_id AND previous_version_id IS NOT NULL AND previous_version_id <> id)
    ),
    CONSTRAINT literacy_observation_revision_unique UNIQUE (observation_id, revision),
    CONSTRAINT literacy_observation_previous_unique UNIQUE (previous_version_id),
    CONSTRAINT literacy_observation_reason_check CHECK (
        (revision = 1 AND revision_reason_code IS NULL)
        OR (revision > 1 AND revision_reason_code IS NOT NULL AND revision_reason_code IN (1, 2, 3, 4))
    ),
    CONSTRAINT literacy_observation_dates_check CHECK (
        isfinite(observed_on) AND observed_on <= (recorded_at AT TIME ZONE 'America/Sao_Paulo')::date
    )
);
COMMENT ON COLUMN literacy_observation_versions.revision_reason_code IS
    '1 correção de lançamento; 2 correção da data informada; 3 revisão pedagógica da classificação; 4 correção de domínio registrado indevidamente.';
COMMENT ON COLUMN literacy_observation_versions.observed_on IS 'Data efetiva da observação, distinta da gravação, nunca inferida do legado.';
CREATE UNIQUE INDEX literacy_observation_original_day_unique
    ON literacy_observation_versions (enrollment_id, academic_period_id, observed_on) WHERE revision = 1;
CREATE INDEX literacy_observation_cut_lookup
    ON literacy_observation_versions (school_id, school_year_id, enrollment_id, term, recorded_at);

CREATE FUNCTION protect_literacy_observation_version() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    predecessor literacy_observation_versions%ROWTYPE;
    entry student_enrollments%ROWTYPE;
    period academic_periods%ROWTYPE;
    school_year school_years%ROWTYPE;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Observações e revisões são imutáveis.' USING ERRCODE = '23514';
    END IF;
    NEW.recorded_at := clock_timestamp();
    IF NEW.revision > 1 THEN
        SELECT * INTO predecessor FROM literacy_observation_versions WHERE id = NEW.previous_version_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Revisão anterior inexistente.' USING ERRCODE = '23503';
        END IF;
        IF predecessor.observation_id IS DISTINCT FROM NEW.observation_id
            OR predecessor.revision::bigint + 1 IS DISTINCT FROM NEW.revision::bigint
            OR predecessor.enrollment_id IS DISTINCT FROM NEW.enrollment_id
            OR predecessor.school_id IS DISTINCT FROM NEW.school_id
            OR predecessor.school_year_id IS DISTINCT FROM NEW.school_year_id
            OR predecessor.school_class_id IS DISTINCT FROM NEW.school_class_id
            OR predecessor.academic_period_id IS DISTINCT FROM NEW.academic_period_id
            OR predecessor.term IS DISTINCT FROM NEW.term
            OR predecessor.rubric_version_id IS DISTINCT FROM NEW.rubric_version_id
            OR NEW.recorded_at < predecessor.recorded_at THEN
            RAISE EXCEPTION 'Revisão deve suceder a versão anterior e preservar o escopo e a rubrica.' USING ERRCODE = '23514';
        END IF;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM literacy_rubric_versions WHERE id = NEW.rubric_version_id) THEN
        RAISE EXCEPTION 'Rubrica inexistente.' USING ERRCODE = '23503';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM literacy_rubric_versions WHERE id = NEW.rubric_version_id AND status = 'published') THEN
        RAISE EXCEPTION 'A observação exige rubrica publicada.' USING ERRCODE = '23514';
    END IF;

    SELECT * INTO entry FROM student_enrollments WHERE id = NEW.enrollment_id
        AND school_id = NEW.school_id AND school_year_id = NEW.school_year_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Vínculo inexistente no escopo informado.' USING ERRCODE = '23503';
    END IF;
    SELECT * INTO period FROM academic_periods WHERE id = NEW.academic_period_id
        AND school_year_id = NEW.school_year_id AND kind = 'bimestre' AND number = NEW.term;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Bimestre inexistente no escopo informado.' USING ERRCODE = '23503';
    END IF;
    SELECT * INTO school_year FROM school_years WHERE id = NEW.school_year_id;
    IF NOT EXISTS (SELECT 1 FROM school_classes WHERE id = NEW.school_class_id
        AND school_id = NEW.school_id AND school_year_id = NEW.school_year_id) THEN
        RAISE EXCEPTION 'Turma inexistente no escopo informado.' USING ERRCODE = '23503';
    END IF;
    IF school_year.status IS DISTINCT FROM 'active' OR school_year.deleted_at IS NOT NULL
        OR school_year.start_date IS NULL OR school_year.end_date IS NULL
        OR NEW.observed_on NOT BETWEEN school_year.start_date AND school_year.end_date
        OR NEW.observed_on NOT BETWEEN period.starts_on AND period.ends_on
        OR entry.deleted_at IS NOT NULL OR entry.started_at IS NULL OR NEW.observed_on < entry.started_at
        OR (entry.ended_at IS NOT NULL AND NEW.observed_on >= entry.ended_at)
        OR (NEW.revision = 1 AND period.closed_at IS NOT NULL)
        OR EXISTS (SELECT 1 FROM class_year_closures WHERE school_class_id = NEW.school_class_id AND closed_at IS NOT NULL)
        OR NOT EXISTS (SELECT 1 FROM school_classes WHERE id = NEW.school_class_id AND status = 'active' AND deleted_at IS NULL)
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Observação fora do período, vínculo ou ciclo escolar disponível.' USING ERRCODE = '23514';
    END IF;
    -- Comprovação pela alocação histórica, não por texto de etapa ou idade.
    IF NOT EXISTS (
        SELECT 1 FROM enrollment_class_allocations a
        WHERE a.enrollment_id = NEW.enrollment_id AND a.school_id = NEW.school_id
            AND a.school_year_id = NEW.school_year_id AND a.school_class_id = NEW.school_class_id
            AND a.valid_from <= NEW.observed_on AND (a.valid_until IS NULL OR a.valid_until > NEW.observed_on)
            AND a.class_type IN (6, 9)
            AND (
                (a.class_inep_stage_code IN (14, 15) AND (a.inep_stage_code IS NULL OR a.inep_stage_code = a.class_inep_stage_code))
                OR (a.class_inep_stage_code IN (22, 23, 56) AND a.inep_stage_code IN (14, 15))
            )
    ) THEN
        RAISE EXCEPTION 'Alocação curricular do primeiro ou segundo ano não comprovada na observação.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER literacy_observation_version_protect BEFORE INSERT OR UPDATE OR DELETE ON literacy_observation_versions
FOR EACH ROW EXECUTE FUNCTION protect_literacy_observation_version();

REVOKE ALL ON TABLE literacy_rubric_versions, literacy_rubric_levels, literacy_observation_versions FROM PUBLIC;
REVOKE INSERT (id, version, status, created_by, created_at, published_by, published_at),
    UPDATE (id, version, status, created_by, created_at, published_by, published_at) ON literacy_rubric_versions FROM PUBLIC;
REVOKE INSERT (rubric_version_id, domain_code, level_code, label, description),
    UPDATE (rubric_version_id, domain_code, level_code, label, description) ON literacy_rubric_levels FROM PUBLIC;
REVOKE INSERT (id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at),
    UPDATE (id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at) ON literacy_observation_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE literacy_rubric_versions, literacy_rubric_levels, literacy_observation_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, version, status, created_by, created_at, published_by, published_at),
            UPDATE (id, version, status, created_by, created_at, published_by, published_at) ON literacy_rubric_versions FROM astuti_aplicacao;
        REVOKE INSERT (rubric_version_id, domain_code, level_code, label, description),
            UPDATE (rubric_version_id, domain_code, level_code, label, description) ON literacy_rubric_levels FROM astuti_aplicacao;
        REVOKE INSERT (id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at),
            UPDATE (id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at) ON literacy_observation_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, version, created_by), UPDATE (status, published_by) ON literacy_rubric_versions TO astuti_aplicacao;
        GRANT SELECT, INSERT (rubric_version_id, domain_code, level_code, label, description) ON literacy_rubric_levels TO astuti_aplicacao;
        GRANT SELECT, INSERT (id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, rubric_version_id, observed_on, writing_level_code, reading_level_code, revision_reason_code, recorded_by) ON literacy_observation_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM literacy_observation_versions)
        OR EXISTS (SELECT 1 FROM literacy_rubric_levels)
        OR EXISTS (SELECT 1 FROM literacy_rubric_versions) THEN
        RAISE EXCEPTION 'Rubricas ou observações existentes: preserve os dados antes de reverter a 000087.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE literacy_observation_versions;
DROP FUNCTION protect_literacy_observation_version();
DROP TABLE literacy_rubric_levels;
DROP FUNCTION protect_literacy_rubric_level();
DROP TABLE literacy_rubric_versions;
DROP FUNCTION protect_literacy_rubric_version();
DROP INDEX literacy_observation_period_parent_scope;
SQL);
    }
};
