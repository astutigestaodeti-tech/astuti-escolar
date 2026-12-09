<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // Histórico de estado/proveniência, não de valores censitários.
        // Reutiliza o índice composto de vínculo da 000079, sem backfill.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE student_enrollments IN SHARE MODE;
CREATE TABLE student_special_education_state_versions (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    domain_code smallint NOT NULL,
    state_code smallint NOT NULL,
    source_code smallint NOT NULL,
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    CONSTRAINT special_education_state_enrollment_scope FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    -- 1 conditions; 2 learning_disorders; 3 exam_resources;
    -- 4 aee_activities; 5 aee_status; 6 support_professional.
    CONSTRAINT special_education_state_domain CHECK (domain_code IN (1, 2, 3, 4, 5, 6)),
    -- Estado da informação por domínio, não categoria ou valor.
    -- 1 desconhecido; 2 em revisão; 3 declarado positivo;
    -- 4 declarado negativo; 5 comprovado positivo;
    -- 6 comprovado negativo; 7 informação recusada.
    CONSTRAINT special_education_state_code CHECK (state_code IN (1, 2, 3, 4, 5, 6, 7)),
    -- 1 sem fonte; 2 declaração do estudante/responsável;
    -- 3 informação da equipe escolar; 4 evidência administrativa.
    -- Nenhuma identificação de documento, diagnóstico ou dado clínico.
    CONSTRAINT special_education_state_source CHECK (source_code IN (1, 2, 3, 4)),
    CONSTRAINT special_education_state_provenance CHECK (
        (state_code = 1 AND source_code = 1)
        OR (state_code = 2 AND source_code IN (1, 2, 3, 4))
        OR (state_code IN (3, 4) AND source_code IN (2, 3))
        OR (state_code IN (5, 6) AND source_code = 4)
        OR (state_code = 7 AND source_code = 2)
    ),
    CONSTRAINT special_education_state_dates CHECK (valid_until IS NULL OR valid_until >= valid_from),
    CONSTRAINT special_education_state_no_overlap EXCLUDE USING gist (
        enrollment_id WITH =, domain_code WITH =, daterange(valid_from, valid_until, '[)') WITH &&
    )
);
CREATE UNIQUE INDEX special_education_state_one_open ON student_special_education_state_versions (enrollment_id, domain_code) WHERE valid_until IS NULL;
CREATE INDEX special_education_state_school_year ON student_special_education_state_versions (school_id, school_year_id);

CREATE FUNCTION protect_student_special_education_state() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.valid_until IS NOT NULL THEN
            RAISE EXCEPTION 'Uma versão de estado deve nascer aberta.' USING ERRCODE = '23514';
        END IF;
        -- Instante de registro fornecido pelo banco, não pelo chamador.
        NEW.recorded_at := clock_timestamp();
        RETURN NEW;
    END IF;

    IF OLD.valid_until IS NOT NULL OR NEW.valid_until IS NULL
        OR (to_jsonb(NEW) - 'valid_until') IS DISTINCT FROM (to_jsonb(OLD) - 'valid_until') THEN
        RAISE EXCEPTION 'A versão do estado permite somente o encerramento de uma vigência aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER student_special_education_state_protect BEFORE INSERT OR UPDATE ON student_special_education_state_versions
FOR EACH ROW EXECUTE FUNCTION protect_student_special_education_state();

REVOKE ALL ON TABLE student_special_education_state_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE student_special_education_state_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE student_special_education_state_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE student_special_education_state_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM student_special_education_state_versions) THEN
        RAISE EXCEPTION 'Histórico de estados da educação especial existente: preserve o schema e os dados antes de reverter.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE student_special_education_state_versions;
DROP FUNCTION protect_student_special_education_state();
SQL);
    }
};
