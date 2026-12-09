<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // N02d (#429): não atribuir autoria ou rótulos a itens legados.
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE student_meal_orientation_items, meal_orientation_catalog IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM meal_orientation_catalog) THEN
        RAISE EXCEPTION 'Catálogo anterior não vazio; preserve os dados e solicite regularização antes da 000086.' USING ERRCODE = '23514';
    END IF;
END;
$$;

CREATE TABLE meal_orientation_catalog_versions (
    catalog_version integer CONSTRAINT meal_catalog_versions_pkey PRIMARY KEY,
    status varchar(12) NOT NULL DEFAULT 'draft',
    created_by uuid NOT NULL,
    created_at timestamp with time zone NOT NULL,
    published_by uuid,
    published_at timestamp with time zone,
    CONSTRAINT meal_catalog_versions_number_check CHECK (catalog_version > 0),
    CONSTRAINT meal_catalog_versions_status_check CHECK (status IN ('draft', 'published')),
    CONSTRAINT meal_catalog_versions_publication_check CHECK (
        (status = 'draft' AND published_by IS NULL AND published_at IS NULL)
        OR (status = 'published' AND published_by IS NOT NULL AND published_at IS NOT NULL)
    ),
    CONSTRAINT meal_catalog_versions_dates_check CHECK (published_at IS NULL OR published_at >= created_at)
);
ALTER TABLE meal_orientation_catalog
    ADD COLUMN operational_label varchar(120) NOT NULL,
    ADD CONSTRAINT meal_orientation_catalog_label_check CHECK (
        length(operational_label) BETWEEN 3 AND 120
        AND operational_label !~ '^[[:space:]]|[[:space:]]$|[[:cntrl:]]'
        AND position(chr(8232) in operational_label) = 0
        AND position(chr(8233) in operational_label) = 0
    ),
    ADD CONSTRAINT meal_orientation_catalog_version_fk FOREIGN KEY (catalog_version)
        REFERENCES meal_orientation_catalog_versions (catalog_version) ON DELETE RESTRICT ON UPDATE RESTRICT;
COMMENT ON COLUMN meal_orientation_catalog.operational_label IS
    'Texto operacional curto da RT, nunca nome de doença, CID, diagnóstico, texto clínico ou dado de aluno.';

CREATE FUNCTION protect_meal_orientation_catalog_version() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Versões do catálogo não podem ser excluídas.' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status IS DISTINCT FROM 'draft' OR NEW.published_by IS NOT NULL OR NEW.published_at IS NOT NULL THEN
            RAISE EXCEPTION 'A versão nasce em rascunho.' USING ERRCODE = '23514';
        END IF;
        NEW.created_at := clock_timestamp();
        RETURN NEW;
    END IF;
    IF OLD.status IS DISTINCT FROM 'draft' OR NEW.status IS DISTINCT FROM 'published'
        OR NEW.published_by IS NULL OR NEW.published_at IS NOT NULL
        OR (to_jsonb(NEW) - 'status' - 'published_by' - 'published_at')
            IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'published_by' - 'published_at') THEN
        RAISE EXCEPTION 'A versão só admite a transição de rascunho para publicada.' USING ERRCODE = '23514';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM meal_orientation_catalog WHERE catalog_version = OLD.catalog_version) THEN
        RAISE EXCEPTION 'Publicação exige itens.' USING ERRCODE = '23514';
    END IF;
    NEW.published_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER meal_catalog_version_protect BEFORE INSERT OR UPDATE OR DELETE ON meal_orientation_catalog_versions
FOR EACH ROW EXECUTE FUNCTION protect_meal_orientation_catalog_version();

CREATE OR REPLACE FUNCTION protect_meal_orientation_catalog() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    version_status varchar(12);
BEGIN
    IF TG_OP = 'DELETE' THEN
        -- Preservar o diagnóstico de violação referencial da 000083,
        -- sem permitir DELETE nem mesmo de código sem referências.
        IF EXISTS (SELECT 1 FROM student_meal_orientation_items
            WHERE catalog_version = OLD.catalog_version AND code = OLD.code) THEN
            RAISE EXCEPTION 'Item de catálogo referenciado por orientação.' USING ERRCODE = '23503';
        END IF;
        RAISE EXCEPTION 'Itens do catálogo não podem ser excluídos.' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        RAISE EXCEPTION 'Itens do catálogo são imutáveis; use outra versão.' USING ERRCODE = '23514';
    END IF;
    -- Manter a validação de domínio da 000083 antes da busca do pai.
    IF NEW.catalog_version <= 0 THEN
        RAISE EXCEPTION 'Número da versão inválido.' USING ERRCODE = '23514';
    END IF;
    SELECT status INTO version_status FROM meal_orientation_catalog_versions
        WHERE catalog_version = NEW.catalog_version FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Versão do catálogo inexistente.' USING ERRCODE = '23503';
    END IF;
    IF version_status IS DISTINCT FROM 'draft' THEN
        RAISE EXCEPTION 'Somente rascunhos aceitam itens.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
DROP TRIGGER meal_orientation_catalog_immutable ON meal_orientation_catalog;
CREATE TRIGGER meal_orientation_catalog_immutable BEFORE INSERT OR UPDATE OR DELETE ON meal_orientation_catalog
FOR EACH ROW EXECUTE FUNCTION protect_meal_orientation_catalog();

CREATE OR REPLACE FUNCTION protect_student_meal_orientation_item() RETURNS trigger LANGUAGE plpgsql AS $$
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
    IF NOT EXISTS (SELECT 1 FROM meal_orientation_catalog_versions WHERE catalog_version = NEW.catalog_version) THEN
        RAISE EXCEPTION 'Versão do catálogo inexistente.' USING ERRCODE = '23503';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM meal_orientation_catalog_versions WHERE catalog_version = NEW.catalog_version AND status = 'published') THEN
        RAISE EXCEPTION 'A orientação exige versão publicada do catálogo.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

REVOKE ALL ON TABLE meal_orientation_catalog_versions, meal_orientation_catalog FROM PUBLIC;
REVOKE INSERT (catalog_version, code, action_kind, operational_label), UPDATE (catalog_version, code, action_kind, operational_label) ON meal_orientation_catalog FROM PUBLIC;
REVOKE INSERT (catalog_version, status, created_by, created_at, published_by, published_at), UPDATE (catalog_version, status, created_by, created_at, published_by, published_at) ON meal_orientation_catalog_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE meal_orientation_catalog_versions, meal_orientation_catalog FROM astuti_aplicacao;
        REVOKE INSERT (catalog_version, code, action_kind, operational_label), UPDATE (catalog_version, code, action_kind, operational_label) ON meal_orientation_catalog FROM astuti_aplicacao;
        REVOKE INSERT (catalog_version, status, created_by, created_at, published_by, published_at), UPDATE (catalog_version, status, created_by, created_at, published_by, published_at) ON meal_orientation_catalog_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (catalog_version, created_by), UPDATE (status, published_by) ON meal_orientation_catalog_versions TO astuti_aplicacao;
        GRANT SELECT, INSERT (catalog_version, code, action_kind, operational_label) ON meal_orientation_catalog TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM meal_orientation_catalog_versions) OR EXISTS (SELECT 1 FROM meal_orientation_catalog) THEN
        RAISE EXCEPTION 'Catálogo versionado existente: preserve os dados antes de reverter a 000086.' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE INSERT (catalog_version, code, action_kind, operational_label), UPDATE (catalog_version, code, action_kind, operational_label) ON meal_orientation_catalog FROM astuti_aplicacao;
        GRANT SELECT ON meal_orientation_catalog TO astuti_aplicacao;
    END IF;
END;
$$;
CREATE OR REPLACE FUNCTION protect_student_meal_orientation_item() RETURNS trigger LANGUAGE plpgsql AS $$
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

CREATE OR REPLACE FUNCTION protect_meal_orientation_catalog() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Código de catálogo publicado é imutável; use outra versão.' USING ERRCODE = '23514';
END;
$$;

DROP TRIGGER meal_orientation_catalog_immutable ON meal_orientation_catalog;
CREATE TRIGGER meal_orientation_catalog_immutable BEFORE UPDATE ON meal_orientation_catalog
FOR EACH ROW EXECUTE FUNCTION protect_meal_orientation_catalog();
ALTER TABLE meal_orientation_catalog
    DROP CONSTRAINT meal_orientation_catalog_version_fk,
    DROP CONSTRAINT meal_orientation_catalog_label_check,
    DROP COLUMN operational_label;
DROP TABLE meal_orientation_catalog_versions;
DROP FUNCTION protect_meal_orientation_catalog_version();
SQL);
    }
};
