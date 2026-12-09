<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // Orientação alimentar é dado sensível. Catálogo vazio até homologação
        // pela RT; nenhum conteúdo da ficha de saúde entra nesta estrutura.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE student_enrollments IN SHARE MODE;

CREATE TABLE meal_orientation_catalog (
    catalog_version integer NOT NULL,
    code integer NOT NULL,
    action_kind integer NOT NULL,
    PRIMARY KEY (catalog_version, code),
    CONSTRAINT meal_orientation_catalog_version_check CHECK (catalog_version > 0),
    CONSTRAINT meal_orientation_catalog_code_check CHECK (code > 0),
    -- 1 evitar; 2 substituição aprovada; 3 prevenção de contato cruzado;
    -- 4 consistência/textura. Nenhum alimento ou substituto é pré-cadastrado.
    CONSTRAINT meal_orientation_catalog_kind_check CHECK (action_kind IN (1, 2, 3, 4))
);

CREATE TABLE student_meal_orientations (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    status varchar(12) NOT NULL DEFAULT 'pending',
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    reason_code integer NOT NULL,
    confirmed_by uuid,
    confirmed_at timestamp with time zone,
    creation_xact xid8 NOT NULL,
    creation_transaction_at timestamp with time zone NOT NULL,
    CONSTRAINT meal_orientation_enrollment_scope FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT meal_orientation_scope_unique UNIQUE (id, enrollment_id, school_id, school_year_id),
    CONSTRAINT meal_orientation_dates CHECK (valid_until IS NULL OR valid_until >= valid_from),
    -- 1 registro inicial; 2 revisão; 3 correção. Não codifica condição de saúde.
    CONSTRAINT meal_orientation_reason CHECK (reason_code IN (1, 2, 3)),
    CONSTRAINT meal_orientation_confirmation CHECK (
        (confirmed_by IS NULL AND confirmed_at IS NULL)
        OR (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL AND confirmed_at >= recorded_at)
    ),
    CONSTRAINT meal_orientation_status CHECK (
        (status = 'pending' AND valid_until IS NULL AND confirmed_by IS NULL AND confirmed_at IS NULL)
        OR (status = 'confirmed' AND valid_until IS NULL AND confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL)
        OR (status = 'closed' AND valid_until IS NOT NULL)
    ),
    CONSTRAINT meal_orientation_no_overlap EXCLUDE USING gist (
        enrollment_id WITH =, daterange(valid_from, valid_until, '[)') WITH &&
    )
);
CREATE UNIQUE INDEX meal_orientation_one_open ON student_meal_orientations (enrollment_id) WHERE valid_until IS NULL;
CREATE INDEX meal_orientation_school_year ON student_meal_orientations (school_id, school_year_id);

CREATE TABLE student_meal_orientation_items (
    orientation_id uuid NOT NULL,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    catalog_version integer NOT NULL,
    code integer NOT NULL,
    PRIMARY KEY (orientation_id, code),
    CONSTRAINT meal_orientation_item_scope FOREIGN KEY (orientation_id, enrollment_id, school_id, school_year_id)
        REFERENCES student_meal_orientations (id, enrollment_id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT meal_orientation_item_catalog FOREIGN KEY (catalog_version, code)
        REFERENCES meal_orientation_catalog (catalog_version, code) ON DELETE RESTRICT ON UPDATE RESTRICT
);
CREATE INDEX meal_orientation_item_catalog_idx ON student_meal_orientation_items (catalog_version, code);

CREATE FUNCTION protect_meal_orientation_catalog() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Código de catálogo publicado é imutável; use outra versão.' USING ERRCODE = '23514';
END;
$$;
CREATE TRIGGER meal_orientation_catalog_immutable BEFORE UPDATE ON meal_orientation_catalog
FOR EACH ROW EXECUTE FUNCTION protect_meal_orientation_catalog();

CREATE FUNCTION protect_student_meal_orientation() RETURNS trigger LANGUAGE plpgsql AS $$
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
CREATE TRIGGER student_meal_orientation_protect BEFORE INSERT OR UPDATE ON student_meal_orientations
FOR EACH ROW EXECUTE FUNCTION protect_student_meal_orientation();

CREATE FUNCTION protect_student_meal_orientation_item() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    parent_orientation student_meal_orientations%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' THEN
        RAISE EXCEPTION 'Os itens da orientação alimentar são imutáveis.' USING ERRCODE = '23514';
    END IF;

    SELECT * INTO parent_orientation FROM student_meal_orientations
        WHERE id = NEW.orientation_id AND enrollment_id = NEW.enrollment_id
            AND school_id = NEW.school_id AND school_year_id = NEW.school_year_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Orientação alimentar inexistente no escopo informado.' USING ERRCODE = '23503';
    END IF;
    IF parent_orientation.status <> 'pending' OR parent_orientation.valid_until IS NOT NULL
        OR parent_orientation.creation_xact IS DISTINCT FROM pg_current_xact_id()
        OR parent_orientation.creation_transaction_at IS DISTINCT FROM transaction_timestamp() THEN
        RAISE EXCEPTION 'Itens só podem ser inseridos na transação de criação da orientação pendente.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER student_meal_orientation_item_protect BEFORE INSERT OR UPDATE ON student_meal_orientation_items
FOR EACH ROW EXECUTE FUNCTION protect_student_meal_orientation_item();

REVOKE ALL ON TABLE meal_orientation_catalog, student_meal_orientations, student_meal_orientation_items FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE meal_orientation_catalog, student_meal_orientations, student_meal_orientation_items FROM astuti_aplicacao;
        GRANT SELECT ON TABLE meal_orientation_catalog TO astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (status, valid_until, confirmed_by, confirmed_at) ON TABLE student_meal_orientations TO astuti_aplicacao;
        GRANT SELECT, INSERT ON TABLE student_meal_orientation_items TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE student_meal_orientation_items, student_meal_orientations, meal_orientation_catalog IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM student_meal_orientation_items)
        OR EXISTS (SELECT 1 FROM student_meal_orientations)
        OR EXISTS (SELECT 1 FROM meal_orientation_catalog) THEN
        RAISE EXCEPTION 'Orientação alimentar ou catálogo existente: preserve o schema e os dados antes de reverter.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE student_meal_orientation_items;
DROP TABLE student_meal_orientations;
DROP TABLE meal_orientation_catalog;
DROP FUNCTION protect_student_meal_orientation_item();
DROP FUNCTION protect_student_meal_orientation();
DROP FUNCTION protect_meal_orientation_catalog();
SQL);
    }
};
