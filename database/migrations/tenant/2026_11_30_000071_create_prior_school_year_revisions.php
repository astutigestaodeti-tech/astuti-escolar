<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE student_prior_school_years
    ADD COLUMN revision_number integer NOT NULL DEFAULT 1,
    ADD COLUMN revision_reason varchar(500),
    ADD COLUMN revision_author_name varchar(255),
    ADD COLUMN source_type varchar(40),
    ADD COLUMN source_reference varchar(250),
    ADD COLUMN source_archive_id uuid,
    ADD COLUMN original_scale varchar(120),
    ADD COLUMN workload_hours numeric(7,2),
    ADD COLUMN confirmed_by uuid,
    ADD COLUMN confirmed_at timestamptz,
    ADD CONSTRAINT prior_source_pair_chk CHECK (
        (source_type IS NULL AND source_reference IS NULL)
        OR (source_type IS NOT NULL AND source_type IN ('historico', 'declaracao', 'ata', 'outro') AND source_reference IS NOT NULL AND length(btrim(source_reference)) > 0)
    ),
    ADD CONSTRAINT prior_workload_chk CHECK (workload_hours IS NULL OR workload_hours >= 0),
    ADD CONSTRAINT prior_confirmation_chk CHECK ((confirmed_by IS NULL) = (confirmed_at IS NULL)),
    ADD CONSTRAINT prior_archive_contract_chk CHECK (source_archive_id IS NULL);

CREATE TABLE student_prior_school_year_revisions (
    prior_school_year_id uuid NOT NULL REFERENCES student_prior_school_years(id) ON DELETE RESTRICT,
    revision_number integer NOT NULL,
    previous_revision_number integer,
    author_id uuid NOT NULL,
    author_name varchar(255),
    recorded_at timestamptz NOT NULL,
    reason varchar(500),
    content jsonb NOT NULL,
    PRIMARY KEY (prior_school_year_id, revision_number),
    FOREIGN KEY (prior_school_year_id, previous_revision_number)
        REFERENCES student_prior_school_year_revisions(prior_school_year_id, revision_number),
    CHECK ((revision_number = 1 AND previous_revision_number IS NULL)
        OR (revision_number > 1 AND previous_revision_number = revision_number - 1
            AND reason IS NOT NULL AND length(btrim(reason)) >= 10))
);

CREATE FUNCTION prior_year_revision_content(p student_prior_school_years) RETURNS jsonb
LANGUAGE sql STABLE AS $$
    SELECT to_jsonb(p) - ARRAY['id','student_id','revision_number','revision_reason',
        'revision_author_name','created_at','updated_at','recorded_by','updated_by','deletion_reason','deleted_by']
$$;

INSERT INTO student_prior_school_year_revisions
    (prior_school_year_id, revision_number, author_id, recorded_at, content)
SELECT id, 1, updated_by, COALESCE(updated_at, created_at, now()), prior_year_revision_content(student_prior_school_years) || jsonb_build_object('verification_state', 'unverified')
FROM student_prior_school_years;

ALTER TABLE student_prior_school_years ADD CONSTRAINT prior_current_revision_fk
    FOREIGN KEY (id, revision_number)
    REFERENCES student_prior_school_year_revisions(prior_school_year_id, revision_number)
    DEFERRABLE INITIALLY DEFERRED;

CREATE FUNCTION guard_prior_year_revision() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        NEW.revision_number := 1;
        NEW.confirmed_by := NULL;
        NEW.confirmed_at := NULL;
    ELSE
        IF NEW.id IS DISTINCT FROM OLD.id OR NEW.student_id IS DISTINCT FROM OLD.student_id
            OR NEW.recorded_by IS DISTINCT FROM OLD.recorded_by THEN
            RAISE EXCEPTION 'Identidade do ano anterior não pode ser alterada.' USING ERRCODE = '23514';
        END IF;
        IF NEW.revision_reason IS NULL OR length(btrim(NEW.revision_reason)) < 10 THEN
            RAISE EXCEPTION 'Informe o motivo da revisão do ano anterior.' USING ERRCODE = '23514';
        END IF;
        IF (prior_year_revision_content(NEW) - ARRAY['confirmed_at','confirmed_by','deleted_at'])
            IS DISTINCT FROM (prior_year_revision_content(OLD) - ARRAY['confirmed_at','confirmed_by','deleted_at']) THEN
            NEW.confirmed_by := NULL;
            NEW.confirmed_at := NULL;
        END IF;
        NEW.revision_number := OLD.revision_number + 1;
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION append_prior_year_revision() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO student_prior_school_year_revisions
        (prior_school_year_id, revision_number, previous_revision_number, author_id, author_name, recorded_at, reason, content)
    VALUES (NEW.id, NEW.revision_number, CASE WHEN NEW.revision_number > 1 THEN NEW.revision_number - 1 END,
        NEW.updated_by, NEW.revision_author_name, now(), NEW.revision_reason, prior_year_revision_content(NEW) || jsonb_build_object('verification_state', CASE WHEN NEW.confirmed_at IS NULL THEN 'unverified' ELSE 'director_confirmed' END));
    RETURN NEW;
END;
$$;

CREATE FUNCTION protect_prior_year_revision() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Revisão do ano anterior é imutável.' USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER prior_year_revision_guard BEFORE INSERT OR UPDATE ON student_prior_school_years
    FOR EACH ROW EXECUTE FUNCTION guard_prior_year_revision();
CREATE TRIGGER prior_year_revision_append AFTER INSERT OR UPDATE ON student_prior_school_years
    FOR EACH ROW EXECUTE FUNCTION append_prior_year_revision();
CREATE FUNCTION guard_prior_revision_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Revisão deve nascer do registro anual.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER prior_year_revisions_insert BEFORE INSERT ON student_prior_school_year_revisions
    FOR EACH ROW EXECUTE FUNCTION guard_prior_revision_insert();
CREATE TRIGGER prior_year_revisions_immutable BEFORE UPDATE OR DELETE ON student_prior_school_year_revisions
    FOR EACH STATEMENT EXECUTE FUNCTION protect_prior_year_revision();
SQL);
    }

    public function down(): void
    {
        if (DB::connection('tenant')->table('student_prior_school_year_revisions')->exists()) {
            throw new RuntimeException('Preserve as revisões dos anos anteriores; reversão com dados proibida.');
        }

        DB::connection('tenant')->unprepared(<<<'SQL'
DROP TRIGGER prior_year_revision_append ON student_prior_school_years;
DROP TRIGGER prior_year_revision_guard ON student_prior_school_years;
DROP FUNCTION append_prior_year_revision();
DROP FUNCTION guard_prior_year_revision();
ALTER TABLE student_prior_school_years DROP CONSTRAINT prior_current_revision_fk;
DROP TABLE student_prior_school_year_revisions;
DROP FUNCTION protect_prior_year_revision();
DROP FUNCTION guard_prior_revision_insert();
DROP FUNCTION prior_year_revision_content(student_prior_school_years);
ALTER TABLE student_prior_school_years
    DROP COLUMN revision_number, DROP COLUMN revision_reason, DROP COLUMN revision_author_name,
    DROP COLUMN source_type, DROP COLUMN source_reference, DROP COLUMN source_archive_id,
    DROP COLUMN original_scale, DROP COLUMN workload_hours, DROP COLUMN confirmed_by, DROP COLUMN confirmed_at;
SQL);
    }
};
