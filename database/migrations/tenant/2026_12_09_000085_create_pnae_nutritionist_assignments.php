<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // N02a (#429): um tenant por município. Usuário e ator são UUIDs
        // da plataforma, sem FK entre bancos. A designação será do N02b.
        // N02c verificará validade da ART/DQT na data, RT vigente, escopo,
        // papel ativo e restrição da QT exclusiva à Educação Infantil.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE student_meal_orientations IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM student_meal_orientations WHERE confirmed_by IS NOT NULL OR confirmed_at IS NOT NULL OR status = 'confirmed') THEN
        RAISE EXCEPTION 'Há confirmações sem base documental. Preserve os registros e solicite revisão antes da 000085.' USING ERRCODE = '23514';
    END IF;
END;
$$;
LOCK TABLE schools IN SHARE MODE;
CREATE TABLE pnae_nutritionist_assignments (
    id uuid PRIMARY KEY,
    user_id uuid NOT NULL,
    assignment_type smallint NOT NULL,
    crn_region smallint NOT NULL,
    crn_number varchar(24) NOT NULL,
    credential_number varchar(40) NOT NULL,
    credential_valid_until date NOT NULL,
    designation_reference varchar(120) NOT NULL,
    direct_individual_employment boolean NOT NULL,
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    creation_xact xid8 NOT NULL,
    creation_transaction_at timestamp with time zone NOT NULL,
    CONSTRAINT pnae_assignment_type_check CHECK (assignment_type IN (1, 2, 3)),
    CONSTRAINT pnae_assignment_crn_region_check CHECK (crn_region BETWEEN 1 AND 20),
    CONSTRAINT pnae_assignment_crn_number_check CHECK (
        length(crn_number) >= 1 AND crn_number !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
    ),
    CONSTRAINT pnae_assignment_credential_check CHECK (
        length(credential_number) >= 1 AND credential_number !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
    ),
    CONSTRAINT pnae_assignment_designation_check CHECK (
        length(designation_reference) >= 3 AND designation_reference !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
    ),
    CONSTRAINT pnae_assignment_rt_direct_check CHECK (assignment_type <> 1 OR direct_individual_employment),
    CONSTRAINT pnae_assignment_dates_check CHECK (valid_until IS NULL OR valid_until >= valid_from),
    -- Designação só com ART/DQT válida no início. Renovação do documento
    -- encerra a atribuição e abre outra; a validade na data de cada
    -- confirmação continua verificada pelo serviço do N02c.
    CONSTRAINT pnae_assignment_credential_dates_check CHECK (credential_valid_until >= valid_from),
    CONSTRAINT pnae_assignment_rt_no_overlap EXCLUDE USING gist (
        daterange(valid_from, valid_until, '[)') WITH &&
    ) WHERE (assignment_type = 1),
    CONSTRAINT pnae_assignment_person_type_no_overlap EXCLUDE USING gist (
        user_id WITH =, assignment_type WITH =, daterange(valid_from, valid_until, '[)') WITH &&
    )
);
COMMENT ON COLUMN pnae_nutritionist_assignments.credential_number IS 'ART para RT; DQT para QT. Identificador administrativo, sem anexos.';
COMMENT ON COLUMN pnae_nutritionist_assignments.designation_reference IS 'Referência curta de portaria ou contrato, não texto clínico.';
COMMENT ON COLUMN pnae_nutritionist_assignments.credential_valid_until IS 'N02c valida a validade documental na data de exercício da autoridade técnica.';
COMMENT ON COLUMN pnae_nutritionist_assignments.assignment_type IS '1 RT; 2 QT; 3 QT exclusiva Educação Infantil. N02c verifica a etapa e o escopo na confirmação.';

CREATE TABLE pnae_nutritionist_assignment_schools (
    assignment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    CONSTRAINT pnae_assignment_schools_pkey PRIMARY KEY (assignment_id, school_id),
    CONSTRAINT pnae_assignment_schools_assignment_fk FOREIGN KEY (assignment_id)
        REFERENCES pnae_nutritionist_assignments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT pnae_assignment_schools_school_fk FOREIGN KEY (school_id)
        REFERENCES schools (id) ON DELETE RESTRICT ON UPDATE RESTRICT
);
CREATE INDEX pnae_assignment_schools_school_idx ON pnae_nutritionist_assignment_schools (school_id);

CREATE FUNCTION protect_pnae_nutritionist_assignment() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Atribuições profissionais não podem ser excluídas.' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.valid_until IS NOT NULL THEN
            RAISE EXCEPTION 'A atribuição profissional nasce aberta.' USING ERRCODE = '23514';
        END IF;
        NEW.creation_xact := pg_current_xact_id();
        NEW.creation_transaction_at := transaction_timestamp();
        NEW.recorded_at := clock_timestamp();
        RETURN NEW;
    END IF;
    IF OLD.valid_until IS NOT NULL OR NEW.valid_until IS NULL
        OR (to_jsonb(NEW) - 'valid_until') IS DISTINCT FROM (to_jsonb(OLD) - 'valid_until') THEN
        RAISE EXCEPTION 'A atribuição profissional permite somente o encerramento da vigência aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER pnae_assignment_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_nutritionist_assignments
FOR EACH ROW EXECUTE FUNCTION protect_pnae_nutritionist_assignment();

CREATE FUNCTION protect_pnae_nutritionist_assignment_school() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    parent_assignment pnae_nutritionist_assignments%ROWTYPE;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'O escopo escolar da atribuição é imutável.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO parent_assignment FROM pnae_nutritionist_assignments WHERE id = NEW.assignment_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Atribuição profissional inexistente.' USING ERRCODE = '23503';
    END IF;
    IF parent_assignment.assignment_type NOT IN (2, 3)
        OR parent_assignment.valid_until IS NOT NULL
        OR parent_assignment.creation_xact IS DISTINCT FROM pg_current_xact_id()
        OR parent_assignment.creation_transaction_at IS DISTINCT FROM transaction_timestamp() THEN
        RAISE EXCEPTION 'Escolas só podem ser incluídas na criação da atribuição QT aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER pnae_assignment_school_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_nutritionist_assignment_schools
FOR EACH ROW EXECUTE FUNCTION protect_pnae_nutritionist_assignment_school();

ALTER TABLE student_meal_orientations
    ADD COLUMN confirmation_basis smallint,
    ADD COLUMN confirmation_document_date date,
    ADD CONSTRAINT meal_orientation_confirmation_basis_check CHECK (confirmation_basis IN (1, 2, 3)),
    ADD CONSTRAINT meal_orientation_confirmation_evidence_check CHECK (
        (confirmed_by IS NULL AND confirmed_at IS NULL AND confirmation_basis IS NULL AND confirmation_document_date IS NULL)
        OR (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL AND confirmation_basis IS NOT NULL AND confirmation_document_date IS NOT NULL)
    );
COMMENT ON COLUMN student_meal_orientations.confirmation_basis IS '1 laudo/relatório médico; 2 avaliação nutricional; 3 ambos. Sem informação clínica.';
COMMENT ON COLUMN student_meal_orientations.confirmation_document_date IS 'Data do documento, preservada no encerramento de orientação confirmada.';

CREATE OR REPLACE FUNCTION protect_student_meal_orientation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'pending' OR NEW.valid_until IS NOT NULL
            OR NEW.confirmed_by IS NOT NULL OR NEW.confirmed_at IS NOT NULL
            OR NEW.confirmation_basis IS NOT NULL OR NEW.confirmation_document_date IS NOT NULL THEN
            RAISE EXCEPTION 'A orientação nasce pendente de confirmação.' USING ERRCODE = '23514';
        END IF;
        -- Marcas atribuídas pelo banco, não pelo usuário; estáveis em savepoints.
        NEW.creation_xact := pg_current_xact_id();
        NEW.creation_transaction_at := transaction_timestamp();
        NEW.recorded_at := clock_timestamp();
        RETURN NEW;
    END IF;

    IF (to_jsonb(NEW) - 'status' - 'valid_until' - 'confirmed_by' - 'confirmed_at' - 'confirmation_basis' - 'confirmation_document_date')
        IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'valid_until' - 'confirmed_by' - 'confirmed_at' - 'confirmation_basis' - 'confirmation_document_date') THEN
        RAISE EXCEPTION 'O conteúdo da orientação alimentar é imutável.' USING ERRCODE = '23514';
    END IF;

    IF OLD.status = 'pending' AND NEW.status = 'confirmed'
        AND NEW.valid_until IS NULL AND NEW.confirmed_by IS NOT NULL
        AND NEW.confirmed_at IS NOT NULL AND NEW.confirmed_at >= OLD.recorded_at
        AND NEW.confirmed_at <= clock_timestamp()
        AND NEW.confirmation_basis IN (1, 2, 3) AND NEW.confirmation_document_date IS NOT NULL
        AND NEW.confirmation_document_date <= (NEW.confirmed_at AT TIME ZONE 'America/Sao_Paulo')::date THEN
        -- Sem itens não há orientação operacional a confirmar. Ausência
        -- de registro não comprova inexistência de restrições.
        IF NOT EXISTS (SELECT 1 FROM student_meal_orientation_items WHERE orientation_id = OLD.id) THEN
            RAISE EXCEPTION 'A confirmação exige orientação operacional catalogada.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status IN ('pending', 'confirmed') AND NEW.status = 'closed'
        AND NEW.valid_until IS NOT NULL
        AND NEW.confirmed_by IS NOT DISTINCT FROM OLD.confirmed_by
        AND NEW.confirmed_at IS NOT DISTINCT FROM OLD.confirmed_at
        AND NEW.confirmation_basis IS NOT DISTINCT FROM OLD.confirmation_basis
        AND NEW.confirmation_document_date IS NOT DISTINCT FROM OLD.confirmation_document_date THEN
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'Transição da orientação alimentar não permitida.' USING ERRCODE = '23514';
END;
$$;

REVOKE ALL ON TABLE pnae_nutritionist_assignments, pnae_nutritionist_assignment_schools FROM PUBLIC;
REVOKE UPDATE (confirmation_basis, confirmation_document_date) ON TABLE student_meal_orientations FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE pnae_nutritionist_assignments, pnae_nutritionist_assignment_schools FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE pnae_nutritionist_assignments TO astuti_aplicacao;
        GRANT SELECT, INSERT ON TABLE pnae_nutritionist_assignment_schools TO astuti_aplicacao;
        GRANT UPDATE (confirmation_basis, confirmation_document_date) ON TABLE student_meal_orientations TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE student_meal_orientations, pnae_nutritionist_assignments, pnae_nutritionist_assignment_schools IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pnae_nutritionist_assignments)
        OR EXISTS (SELECT 1 FROM pnae_nutritionist_assignment_schools)
        OR EXISTS (SELECT 1 FROM student_meal_orientations WHERE confirmation_basis IS NOT NULL OR confirmation_document_date IS NOT NULL) THEN
        RAISE EXCEPTION 'Atribuição profissional ou base documental existente: preserve os dados antes de reverter a 000085.' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE UPDATE (confirmation_basis, confirmation_document_date) ON TABLE student_meal_orientations FROM astuti_aplicacao;
    END IF;
END;
$$;
CREATE OR REPLACE FUNCTION protect_student_meal_orientation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'pending' OR NEW.valid_until IS NOT NULL
            OR NEW.confirmed_by IS NOT NULL OR NEW.confirmed_at IS NOT NULL THEN
            RAISE EXCEPTION 'A orientação nasce pendente de confirmação.' USING ERRCODE = '23514';
        END IF;
        -- Marcas atribuídas pelo banco, não pelo usuário; estáveis em savepoints.
        NEW.creation_xact := pg_current_xact_id();
        NEW.creation_transaction_at := transaction_timestamp();
        NEW.recorded_at := clock_timestamp();
        RETURN NEW;
    END IF;

    IF (to_jsonb(NEW) - 'status' - 'valid_until' - 'confirmed_by' - 'confirmed_at')
        IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'valid_until' - 'confirmed_by' - 'confirmed_at') THEN
        RAISE EXCEPTION 'O conteúdo da orientação alimentar é imutável.' USING ERRCODE = '23514';
    END IF;

    IF OLD.status = 'pending' AND NEW.status = 'confirmed'
        AND NEW.valid_until IS NULL AND NEW.confirmed_by IS NOT NULL
        AND NEW.confirmed_at IS NOT NULL AND NEW.confirmed_at >= OLD.recorded_at
        AND NEW.confirmed_at <= clock_timestamp() THEN
        -- Sem itens não há orientação operacional a confirmar. Ausência
        -- de registro não comprova inexistência de restrições.
        IF NOT EXISTS (SELECT 1 FROM student_meal_orientation_items WHERE orientation_id = OLD.id) THEN
            RAISE EXCEPTION 'A confirmação exige orientação operacional catalogada.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status IN ('pending', 'confirmed') AND NEW.status = 'closed'
        AND NEW.valid_until IS NOT NULL
        AND NEW.confirmed_by IS NOT DISTINCT FROM OLD.confirmed_by
        AND NEW.confirmed_at IS NOT DISTINCT FROM OLD.confirmed_at THEN
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'Transição da orientação alimentar não permitida.' USING ERRCODE = '23514';
END;
$$;

ALTER TABLE student_meal_orientations
    DROP CONSTRAINT meal_orientation_confirmation_evidence_check,
    DROP CONSTRAINT meal_orientation_confirmation_basis_check,
    DROP COLUMN confirmation_document_date,
    DROP COLUMN confirmation_basis;
DROP TABLE pnae_nutritionist_assignment_schools;
DROP TABLE pnae_nutritionist_assignments;
DROP FUNCTION protect_pnae_nutritionist_assignment_school();
DROP FUNCTION protect_pnae_nutritionist_assignment();
SQL);
    }
};
