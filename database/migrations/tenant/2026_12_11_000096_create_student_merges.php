<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE students
    ADD COLUMN merged_into_id uuid REFERENCES students(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD COLUMN merged_at timestamptz,
    ADD CONSTRAINT student_merge_pair_check CHECK ((merged_into_id IS NULL) = (merged_at IS NULL)),
    ADD CONSTRAINT student_merge_self_check CHECK (merged_into_id IS DISTINCT FROM id);

CREATE INDEX students_merged_into_idx ON students(merged_into_id) WHERE merged_into_id IS NOT NULL;

CREATE TABLE student_merges (
    id uuid PRIMARY KEY,
    kept_student_id uuid NOT NULL REFERENCES students(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    merged_student_id uuid NOT NULL REFERENCES students(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    reason varchar(500) NOT NULL CHECK (char_length(reason) BETWEEN 10 AND 500),
    merged_by uuid NOT NULL,
    merged_at timestamptz NOT NULL,
    reverted_by uuid,
    reverted_at timestamptz,
    revert_reason varchar(500),
    preview_sha256 char(64) NOT NULL CHECK (preview_sha256 ~ '^[0-9a-f]{64}$'),
    post_state_sha256 char(64) NOT NULL CHECK (post_state_sha256 ~ '^[0-9a-f]{64}$'),
    original_school_ids jsonb NOT NULL CHECK (jsonb_typeof(original_school_ids) = 'array'),
    UNIQUE (id, merged_student_id, kept_student_id),
    CHECK (kept_student_id <> merged_student_id),
    CHECK ((reverted_at IS NULL AND reverted_by IS NULL AND revert_reason IS NULL)
        OR (reverted_at IS NOT NULL AND reverted_by IS NOT NULL AND revert_reason IS NOT NULL
            AND reverted_at >= merged_at AND char_length(revert_reason) BETWEEN 10 AND 500))
);

CREATE UNIQUE INDEX student_merges_one_active ON student_merges(merged_student_id) WHERE reverted_at IS NULL;
CREATE INDEX student_merges_keeper_idx ON student_merges(kept_student_id);

CREATE TABLE student_merge_moves (
    merge_id uuid NOT NULL REFERENCES student_merges(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    position integer NOT NULL CHECK (position > 0),
    table_name varchar(63) NOT NULL,
    row_id uuid NOT NULL,
    from_student_id uuid NOT NULL REFERENCES students(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    to_student_id uuid NOT NULL REFERENCES students(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    PRIMARY KEY (merge_id, position),
    UNIQUE (merge_id, table_name, row_id),
    FOREIGN KEY (merge_id, from_student_id, to_student_id) REFERENCES student_merges(id, merged_student_id, kept_student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CHECK (from_student_id <> to_student_id)
);
COMMENT ON COLUMN student_merge_moves.row_id IS 'Nas tabelas com PK student_id, é o UUID de origem; a PK de destino é to_student_id.';
COMMENT ON COLUMN student_merges.post_state_sha256 IS 'Assinatura dos identificadores e versões de linhas após a operação, sem valores pessoais.';

CREATE FUNCTION guard_student_merge_identity() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target record;
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.merged_into_id IS NOT NULL
        AND (to_jsonb(NEW) - 'merged_into_id' - 'merged_at') IS DISTINCT FROM
            (to_jsonb(OLD) - 'merged_into_id' - 'merged_at') THEN
        RAISE EXCEPTION 'Cadastro unificado somente para leitura.' USING ERRCODE = '23514';
    END IF;
    IF NEW.merged_into_id IS NOT NULL THEN
        SELECT id, merged_into_id, deleted_at INTO target
            FROM students WHERE id = NEW.merged_into_id FOR UPDATE;
        IF NOT FOUND OR target.merged_into_id IS NOT NULL OR target.deleted_at IS NOT NULL
            OR NEW.deleted_at IS NOT NULL OR EXISTS (
                SELECT 1 FROM students WHERE merged_into_id = NEW.id
            ) THEN
            RAISE EXCEPTION 'Cadeia de unificação ou cadastro indisponível.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NEW.deleted_at IS NOT NULL AND EXISTS (
        SELECT 1 FROM students WHERE merged_into_id = NEW.id
    ) THEN
        RAISE EXCEPTION 'Cadastro mantido em unificação ativa.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER student_merge_identity_guard BEFORE INSERT OR UPDATE ON students
    FOR EACH ROW EXECUTE FUNCTION guard_student_merge_identity();

CREATE FUNCTION protect_student_merge_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' OR TG_TABLE_NAME = 'student_merge_moves' THEN
        RAISE EXCEPTION 'Histórico de unificação imutável.' USING ERRCODE = '23514';
    END IF;
    IF OLD.reverted_at IS NOT NULL OR NEW.reverted_at IS NULL
        OR (to_jsonb(NEW) - 'reverted_by' - 'reverted_at' - 'revert_reason') IS DISTINCT FROM
           (to_jsonb(OLD) - 'reverted_by' - 'reverted_at' - 'revert_reason') THEN
        RAISE EXCEPTION 'Histórico de unificação imutável.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER student_merge_history_guard BEFORE UPDATE OR DELETE ON student_merges
    FOR EACH ROW EXECUTE FUNCTION protect_student_merge_history();
CREATE TRIGGER student_merge_moves_guard BEFORE UPDATE OR DELETE ON student_merge_moves
    FOR EACH ROW EXECUTE FUNCTION protect_student_merge_history();

-- Impede novos vínculos com identidade unificada, inclusive por importação
-- e concorrência com escritores que não usam o serviço de unificação.
CREATE FUNCTION guard_student_merge_reference() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target record;
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.student_id IS DISTINCT FROM NEW.student_id
        AND EXISTS (SELECT 1 FROM students WHERE id = OLD.student_id AND merged_into_id IS NOT NULL) THEN
        RAISE EXCEPTION 'Referência histórica do cadastro unificado.' USING ERRCODE = '23514';
    END IF;
    IF NEW.student_id IS NULL THEN
        RETURN NEW;
    END IF;
    SELECT merged_into_id INTO target FROM students WHERE id = NEW.student_id FOR SHARE;
    IF FOUND AND target.merged_into_id IS NOT NULL THEN
        RAISE EXCEPTION 'Cadastro unificado não admite novo vínculo.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
DO $$
DECLARE
    relation_name text;
BEGIN
    FOREACH relation_name IN ARRAY ARRAY[
        'student_enrollments', 'student_guardians', 'student_pickup_authorizations',
        'student_pickup_restrictions', 'attendance_marks', 'student_health_profiles',
        'student_health_alerts', 'waitlist_requests', 'student_special_education',
        'active_search_cases', 'multiprofessional_requests', 'student_census',
        'presence_registrations', 'student_exits', 'issued_documents',
        'student_prior_school_years', 'absence_justifications', 'archive_documents',
        'archive_document_versions', 'archive_originals'
    ] LOOP
        EXECUTE format('CREATE TRIGGER student_merge_reference_guard BEFORE INSERT OR UPDATE OF student_id ON %I FOR EACH ROW EXECUTE FUNCTION guard_student_merge_reference()', relation_name);
    END LOOP;
END;
$$;

-- O identificador oficial não possui FK para students.
CREATE FUNCTION guard_student_merge_inep() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target record;
BEGIN
    IF NEW.kind = 'student' THEN
        SELECT merged_into_id INTO target FROM students WHERE id = NEW.entity_id FOR SHARE;
        IF FOUND AND target.merged_into_id IS NOT NULL THEN
            RAISE EXCEPTION 'Identificador de cadastro unificado.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER student_merge_inep_guard BEFORE INSERT OR UPDATE OF kind, entity_id ON inep_identifiers
    FOR EACH ROW EXECUTE FUNCTION guard_student_merge_inep();

-- Filhos por matrícula adquirem trava compartilhada da mesma linha que
-- a unificação bloqueia exclusivamente, inclusive em correções sem troca de FK.
CREATE FUNCTION guard_student_merge_enrollment_dependency() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    entry_ids uuid[] := ARRAY[]::uuid[];
    field text;
BEGIN
    FOREACH field IN ARRAY TG_ARGV LOOP
        IF TG_OP <> 'INSERT' THEN
            entry_ids := array_append(entry_ids, (to_jsonb(OLD)->>field)::uuid);
        END IF;
        IF TG_OP <> 'DELETE' THEN
            entry_ids := array_append(entry_ids, (to_jsonb(NEW)->>field)::uuid);
        END IF;
    END LOOP;
    PERFORM 1 FROM student_enrollments WHERE id = ANY(entry_ids) ORDER BY id FOR SHARE;
    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    RETURN NEW;
END;
$$;
DO $$
DECLARE
    relation record;
BEGIN
    FOR relation IN
        SELECT schema_name, table_name, string_agg(quote_literal(column_name), ', ' ORDER BY column_name) AS arguments
        FROM (
            SELECT DISTINCT n.nspname AS schema_name, t.relname AS table_name, a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            JOIN LATERAL unnest(c.conkey, c.confkey) AS k(source, target) ON true
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.source
            JOIN pg_attribute b ON b.attrelid = c.confrelid AND b.attnum = k.target
            WHERE c.contype = 'f' AND c.confrelid = 'public.student_enrollments'::regclass
                AND n.nspname = 'public' AND b.attname = 'id'
        ) references_by_enrollment
        GROUP BY schema_name, table_name
        ORDER BY schema_name, table_name
    LOOP
        EXECUTE format('CREATE TRIGGER student_merge_dependency_guard BEFORE INSERT OR UPDATE OR DELETE ON %I.%I FOR EACH ROW EXECUTE FUNCTION guard_student_merge_enrollment_dependency(%s)', relation.schema_name, relation.table_name, relation.arguments);
    END LOOP;
END;
$$;

REVOKE ALL ON student_merges, student_merge_moves FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON student_merges, student_merge_moves FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (reverted_by, reverted_at, revert_reason) ON student_merges TO astuti_aplicacao;
        GRANT SELECT, INSERT ON student_merge_moves TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM student_merges)
        OR EXISTS (SELECT 1 FROM student_merge_moves)
        OR EXISTS (SELECT 1 FROM students WHERE merged_into_id IS NOT NULL) THEN
        RAISE EXCEPTION 'Não é possível remover histórico de unificações.';
    END IF;
END;
$$;
DO $$
DECLARE
    relation_name text;
BEGIN
    FOREACH relation_name IN ARRAY ARRAY[
        'student_enrollments', 'student_guardians', 'student_pickup_authorizations',
        'student_pickup_restrictions', 'attendance_marks', 'student_health_profiles',
        'student_health_alerts', 'waitlist_requests', 'student_special_education',
        'active_search_cases', 'multiprofessional_requests', 'student_census',
        'presence_registrations', 'student_exits', 'issued_documents',
        'student_prior_school_years', 'absence_justifications', 'archive_documents',
        'archive_document_versions', 'archive_originals'
    ] LOOP
        EXECUTE format('DROP TRIGGER student_merge_reference_guard ON %I', relation_name);
    END LOOP;
END;
$$;
DROP FUNCTION guard_student_merge_reference();
DROP TRIGGER student_merge_inep_guard ON inep_identifiers;
DROP FUNCTION guard_student_merge_inep();
DO $$
DECLARE
    relation record;
BEGIN
    FOR relation IN
        SELECT n.nspname AS schema_name, t.relname AS table_name
        FROM pg_trigger g JOIN pg_class t ON t.oid = g.tgrelid
        JOIN pg_namespace n ON n.oid = t.relnamespace
        WHERE g.tgname = 'student_merge_dependency_guard' AND n.nspname = 'public'
    LOOP
        EXECUTE format('DROP TRIGGER student_merge_dependency_guard ON %I.%I', relation.schema_name, relation.table_name);
    END LOOP;
END;
$$;
DROP FUNCTION guard_student_merge_enrollment_dependency();
DROP TRIGGER student_merge_moves_guard ON student_merge_moves;
DROP TRIGGER student_merge_history_guard ON student_merges;
DROP FUNCTION protect_student_merge_history();
DROP TABLE student_merge_moves;
DROP TABLE student_merges;
DROP TRIGGER student_merge_identity_guard ON students;
DROP FUNCTION guard_student_merge_identity();
ALTER TABLE students DROP COLUMN merged_into_id, DROP COLUMN merged_at;
SQL);
    }
};
