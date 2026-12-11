<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE eja_completion_policies (
    id uuid PRIMARY KEY,
    version integer NOT NULL UNIQUE CHECK (version > 0),
    inep_stage_code integer NOT NULL CHECK (inep_stage_code = 70),
    required_minutes integer NOT NULL CHECK (required_minutes >= 96000),
    confirmation_role varchar(24) NOT NULL CHECK (
        confirmation_role IN ('school_director', 'school_secretary', 'both')
    ),
    normative_reference varchar(1000) NOT NULL CHECK (
        char_length(btrim(normative_reference)) BETWEEN 10 AND 1000
    ),
    curricular_requirements jsonb NOT NULL CHECK (
        jsonb_typeof(curricular_requirements) = 'array'
        AND jsonb_array_length(curricular_requirements) > 0
    ),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (id, inep_stage_code, required_minutes)
);

COMMENT ON TABLE eja_completion_policies IS
    'Configuração normativa própria do município, versionada por INSERT. Ausência de política impede confirmação.';

COMMENT ON COLUMN eja_completion_policies.required_minutes IS
    'Carga mínima em minutos de hora-relógio. Piso nacional de 96000 minutos para o segundo segmento.';

COMMENT ON COLUMN eja_completion_policies.confirmation_role IS
    'Autoridade escolar prevista na regulamentação municipal, sempre com escopo na própria escola.';

COMMENT ON COLUMN eja_completion_policies.curricular_requirements IS
    'Unidades curriculares distintas e identificáveis, aprovadas pela rede municipal.';

CREATE TABLE student_eja_completion_versions (
    id uuid PRIMARY KEY,
    student_id uuid NOT NULL REFERENCES students(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    school_id uuid NOT NULL REFERENCES schools(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    school_year_id uuid NOT NULL REFERENCES school_years(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    student_enrollment_id uuid NOT NULL,
    policy_id uuid NOT NULL,
    inep_stage_code integer NOT NULL CHECK (inep_stage_code = 70),
    version integer NOT NULL CHECK (version > 0),
    previous_version_id uuid,
    previous_version_number integer GENERATED ALWAYS AS (
        CASE WHEN version > 1 THEN version - 1 ELSE NULL END
    ) STORED,
    decision varchar(20) NOT NULL CHECK (
        decision IN ('reconhecida', 'nao_reconhecida')
    ),
    required_minutes integer NOT NULL CHECK (
        required_minutes >= 96000
    ),
    recognized_minutes integer NOT NULL CHECK (
        recognized_minutes >= 0
    ),
    completed_on date,
    recognized_units jsonb NOT NULL CHECK (
        jsonb_typeof(recognized_units) = 'array'
    ),
    evidence_sha256 char(64) NOT NULL CHECK (
        evidence_sha256 COLLATE "C" ~ '^[0-9a-f]{64}$'
    ),
    reason_code varchar(32) NOT NULL CHECK (
        reason_code IN (
            'integralizacao_confirmada',
            'carga_insuficiente',
            'evidencia_pendente',
            'revisao_academica'
        )
    ),
    confirmed_by uuid NOT NULL,
    confirmed_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    UNIQUE (student_id, version),
    UNIQUE (id, student_id, version),
    UNIQUE (previous_version_id),

    FOREIGN KEY (
        student_enrollment_id, school_id, student_id, school_year_id
    ) REFERENCES student_enrollments (
        id, school_id, student_id, school_year_id
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    FOREIGN KEY (
        policy_id, inep_stage_code, required_minutes
    ) REFERENCES eja_completion_policies (
        id, inep_stage_code, required_minutes
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    FOREIGN KEY (
        previous_version_id, student_id, previous_version_number
    ) REFERENCES student_eja_completion_versions (
        id, student_id, version
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    CHECK (
        (version = 1 AND previous_version_id IS NULL)
        OR
        (version > 1 AND previous_version_id IS NOT NULL)
    ),

    CHECK (
        (
            decision = 'reconhecida'
            AND recognized_minutes >= required_minutes
            AND completed_on IS NOT NULL
            AND isfinite(completed_on)
            AND jsonb_array_length(recognized_units) > 0
            AND reason_code = 'integralizacao_confirmada'
        )
        OR
        (
            decision = 'nao_reconhecida'
            AND completed_on IS NULL
            AND reason_code IN (
                'carga_insuficiente',
                'evidencia_pendente',
                'revisao_academica'
            )
        )
    ),

    CHECK (
        reason_code <> 'carga_insuficiente'
        OR recognized_minutes < required_minutes
    ),

    CHECK (
        (jsonb_array_length(recognized_units) = 0)
        = (recognized_minutes = 0)
    )
);

CREATE INDEX student_eja_completion_school_student_idx
    ON student_eja_completion_versions(school_id, student_id, version DESC);

CREATE INDEX student_eja_completion_enrollment_idx
    ON student_eja_completion_versions(student_enrollment_id);

COMMENT ON TABLE student_eja_completion_versions IS
    'Decisão acadêmica individual de integralização da EJA, independente da emissão de certificado. Revisões somente por INSERT.';

COMMENT ON COLUMN student_eja_completion_versions.policy_id IS
    'Referência à versão imutável da norma e dos requisitos curriculares municipais aplicados.';

COMMENT ON COLUMN student_eja_completion_versions.recognized_units IS
    'Unidades curriculares reconhecidas, referências administrativas e hashes das fontes. Proibidos textos pessoais, clínicos ou pedagógicos livres.';

COMMENT ON COLUMN student_eja_completion_versions.evidence_sha256 IS
    'SHA-256 semântico calculado sobre a política, a decisão e as evidências estruturadas. Não equivale a assinatura digital.';

CREATE FUNCTION protect_eja_completion_version()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Registro versionado da EJA é imutável.'
        USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER eja_completion_policy_immutable
    BEFORE UPDATE OR DELETE ON eja_completion_policies
    FOR EACH STATEMENT
    EXECUTE FUNCTION protect_eja_completion_version();

CREATE TRIGGER student_eja_completion_immutable
    BEFORE UPDATE OR DELETE ON student_eja_completion_versions
    FOR EACH STATEMENT
    EXECUTE FUNCTION protect_eja_completion_version();

CREATE FUNCTION guard_eja_completion_insert()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    prior record;
BEGIN
    -- Namespace próprio da integralização da EJA.
    PERFORM pg_advisory_xact_lock(
        hashtextextended('student_eja_completion:' || NEW.student_id::text, 0)
    );

    SELECT id, version INTO prior
        FROM student_eja_completion_versions
        WHERE student_id = NEW.student_id
        ORDER BY version DESC
        LIMIT 1;

    IF NOT FOUND THEN
        IF NEW.version <> 1 OR NEW.previous_version_id IS NOT NULL THEN
            RAISE EXCEPTION 'Primeira versão da integralização inválida.'
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.version::bigint <> prior.version::bigint + 1
        OR NEW.previous_version_id IS DISTINCT FROM prior.id THEN
        RAISE EXCEPTION 'Versão da integralização desatualizada.'
            USING ERRCODE = '23514';
    END IF;

    NEW.confirmed_at := clock_timestamp();

    RETURN NEW;
END;
$$;

CREATE TRIGGER student_eja_completion_insert_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_eja_completion_insert();

-- Reutiliza as proteções de identidade e de dependência da 000096.
CREATE TRIGGER student_merge_reference_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_reference();

CREATE TRIGGER student_merge_dependency_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_enrollment_dependency(
        'student_enrollment_id'
    );

REVOKE ALL ON eja_completion_policies,
    student_eja_completion_versions FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao'
    ) THEN
        REVOKE ALL ON eja_completion_policies,
            student_eja_completion_versions FROM astuti_aplicacao;

        GRANT SELECT ON eja_completion_policies
            TO astuti_aplicacao;

        GRANT SELECT, INSERT (
            id,
            student_id,
            school_id,
            school_year_id,
            student_enrollment_id,
            policy_id,
            inep_stage_code,
            version,
            previous_version_id,
            decision,
            required_minutes,
            recognized_minutes,
            completed_on,
            recognized_units,
            evidence_sha256,
            reason_code,
            confirmed_by
        ) ON student_eja_completion_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');

        $db->statement(
            'LOCK TABLE student_eja_completion_versions, eja_completion_policies IN ACCESS EXCLUSIVE MODE'
        );

        if ($db->table('student_eja_completion_versions')->exists()
            || $db->table('eja_completion_policies')->exists()) {
            throw new RuntimeException(
                'Existem registros ou políticas da EJA. Reversão recusada.'
            );
        }

        $db->unprepared(<<<'SQL'
DROP TABLE student_eja_completion_versions;
DROP TABLE eja_completion_policies;
DROP FUNCTION guard_eja_completion_insert();
DROP FUNCTION protect_eja_completion_version();
SQL);
    }
};
