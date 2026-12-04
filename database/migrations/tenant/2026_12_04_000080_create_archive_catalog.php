<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE UNIQUE INDEX archive_enrollment_custody_scope ON student_enrollments (id, school_id, student_id);
CREATE UNIQUE INDEX archive_enrollment_year_scope ON student_enrollments (id, school_id, student_id, school_year_id);

CREATE TABLE archive_documents (
    id uuid PRIMARY KEY,
    school_id uuid NOT NULL,
    student_id uuid NOT NULL,
    custody_enrollment_id uuid NOT NULL,
    school_year_id uuid,
    series varchar(40) NOT NULL DEFAULT 'prior_school_transcript',
    source_type varchar(24) NOT NULL,
    status varchar(24) NOT NULL DEFAULT 'active',
    recorded_by uuid NOT NULL,
    recorded_at timestamp without time zone NOT NULL,
    origin_year_from integer,
    origin_year_until integer,
    CONSTRAINT archive_document_custody_fk FOREIGN KEY (custody_enrollment_id, school_id, student_id)
        REFERENCES student_enrollments (id, school_id, student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_document_year_fk FOREIGN KEY (custody_enrollment_id, school_id, student_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, student_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_document_series_chk CHECK (series = 'prior_school_transcript'),
    CONSTRAINT archive_document_source_chk CHECK (source_type IN ('physical_scan', 'digital_received')),
    CONSTRAINT archive_document_status_chk CHECK (status IN ('active', 'archived')),
    CONSTRAINT archive_document_origin_year_chk CHECK (
        (origin_year_from IS NULL OR origin_year_from BETWEEN 1 AND 9999)
        AND (origin_year_until IS NULL OR origin_year_until BETWEEN 1 AND 9999)
        AND (origin_year_until IS NULL OR (origin_year_from IS NOT NULL AND origin_year_until >= origin_year_from))
    ),
    CONSTRAINT archive_document_scope_unique UNIQUE (id, school_id, student_id)
);
CREATE INDEX archive_document_school_student_idx ON archive_documents (school_id, student_id);
CREATE INDEX archive_document_custody_idx ON archive_documents (custody_enrollment_id);

CREATE TABLE archive_originals (
    id uuid PRIMARY KEY,
    document_id uuid NOT NULL,
    school_id uuid NOT NULL,
    student_id uuid NOT NULL,
    storage_key uuid NOT NULL UNIQUE,
    mime_type varchar(127) NOT NULL,
    size_bytes bigint NOT NULL,
    sha256 varchar(64) NOT NULL,
    received_at timestamp without time zone NOT NULL,
    status varchar(24) NOT NULL DEFAULT 'preparing',
    CONSTRAINT archive_original_document_fk FOREIGN KEY (document_id, school_id, student_id)
        REFERENCES archive_documents (id, school_id, student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_original_scope_unique UNIQUE (id, document_id, school_id, student_id),
    CONSTRAINT archive_original_size_chk CHECK (size_bytes > 0),
    CONSTRAINT archive_original_hash_chk CHECK (sha256 COLLATE "C" ~ '^[0-9a-f]{64}$'),
    -- Sintaxe de MIME, não lista de formatos admitidos. A allowlist e os
    -- limites de ingestão serão aprovados em ensaio antes do PR3.
    CONSTRAINT archive_original_mime_chk CHECK (mime_type COLLATE "C" ~ '^[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*$'),
    CONSTRAINT archive_original_status_chk CHECK (status IN ('preparing', 'quarantined', 'available', 'unavailable', 'integrity_mismatch', 'recovered'))
);
CREATE INDEX archive_original_document_idx ON archive_originals (document_id);
-- Índice não único, apenas no documento/escopo autorizado. Não deduplicar
-- armazenamento nem consultar hashes globalmente.
CREATE INDEX archive_original_duplicate_idx ON archive_originals (school_id, student_id, document_id, sha256, size_bytes);

CREATE TABLE archive_document_versions (
    id uuid PRIMARY KEY,
    document_id uuid NOT NULL,
    school_id uuid NOT NULL,
    student_id uuid NOT NULL,
    original_id uuid NOT NULL UNIQUE,
    version_number integer NOT NULL,
    previous_version_number integer GENERATED ALWAYS AS (
        CASE WHEN version_number > 1 THEN version_number - 1 END
    ) STORED,
    received_at timestamp without time zone NOT NULL,
    received_by uuid NOT NULL,
    source_type varchar(24) NOT NULL,
    document_date date,
    digitized_on date,
    reason_code varchar(24),
    status varchar(24) NOT NULL DEFAULT 'pending_review',
    CONSTRAINT archive_version_document_fk FOREIGN KEY (document_id, school_id, student_id)
        REFERENCES archive_documents (id, school_id, student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_version_original_fk FOREIGN KEY (original_id, document_id, school_id, student_id)
        REFERENCES archive_originals (id, document_id, school_id, student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_version_sequence_unique UNIQUE (document_id, version_number),
    CONSTRAINT archive_version_predecessor_fk FOREIGN KEY (document_id, previous_version_number)
        REFERENCES archive_document_versions (document_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT archive_version_number_chk CHECK (version_number > 0),
    CONSTRAINT archive_version_source_chk CHECK (source_type IN ('physical_scan', 'digital_received')),
    CONSTRAINT archive_version_reason_chk CHECK (
        (version_number = 1 AND reason_code IS NULL)
        OR (version_number > 1 AND reason_code IS NOT NULL AND reason_code IN ('new_capture', 'corrected_source', 'additional_receipt'))
    ),
    CONSTRAINT archive_version_status_chk CHECK (status IN ('pending_review', 'confirmed', 'review_divergent', 'superseded'))
);

CREATE FUNCTION protect_archive_catalog() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF (TG_TABLE_NAME = 'archive_documents' AND NEW.status <> 'active')
            OR (TG_TABLE_NAME = 'archive_document_versions' AND NEW.status <> 'pending_review')
            OR (TG_TABLE_NAME = 'archive_originals' AND NEW.status NOT IN ('preparing', 'quarantined', 'available')) THEN
            RAISE EXCEPTION 'Estado inicial do acervo inválido.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;

    -- A coluna gerada ainda não tem valor definitivo no BEFORE UPDATE.
    -- Ela é função do número de versão, que também é imutável.
    IF (to_jsonb(NEW) - 'status' - 'previous_version_number')
        IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'previous_version_number') THEN
        RAISE EXCEPTION 'Metadados do acervo são imutáveis.' USING ERRCODE = '23514';
    END IF;
    IF NEW.status = OLD.status THEN
        RETURN NEW;
    END IF;

    IF TG_TABLE_NAME = 'archive_documents' THEN
        IF OLD.status = 'active' AND NEW.status = 'archived' THEN
            RETURN NEW;
        END IF;
    ELSIF TG_TABLE_NAME = 'archive_document_versions' THEN
        IF (OLD.status IN ('pending_review', 'review_divergent') AND NEW.status = 'confirmed')
            OR (OLD.status IN ('pending_review', 'confirmed') AND NEW.status = 'review_divergent') THEN
            RETURN NEW;
        END IF;
        IF OLD.status <> 'superseded' AND NEW.status = 'superseded' THEN
            IF EXISTS (SELECT 1 FROM archive_document_versions v
                WHERE v.document_id = OLD.document_id AND v.previous_version_number = OLD.version_number) THEN
                RETURN NEW;
            END IF;
        END IF;
    ELSIF TG_TABLE_NAME = 'archive_originals' THEN
        IF (OLD.status = 'preparing' AND NEW.status IN ('quarantined', 'available', 'unavailable', 'integrity_mismatch'))
            OR (OLD.status = 'quarantined' AND NEW.status IN ('available', 'unavailable', 'integrity_mismatch'))
            OR (OLD.status IN ('available', 'recovered') AND NEW.status IN ('unavailable', 'integrity_mismatch'))
            OR (OLD.status IN ('unavailable', 'integrity_mismatch') AND NEW.status = 'recovered') THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION 'Transição de estado do acervo inválida.' USING ERRCODE = '23514';
END;
$$;
CREATE TRIGGER archive_document_protect BEFORE INSERT OR UPDATE ON archive_documents
FOR EACH ROW EXECUTE FUNCTION protect_archive_catalog();
CREATE TRIGGER archive_original_protect BEFORE INSERT OR UPDATE ON archive_originals
FOR EACH ROW EXECUTE FUNCTION protect_archive_catalog();
CREATE TRIGGER archive_version_protect BEFORE INSERT OR UPDATE ON archive_document_versions
FOR EACH ROW EXECUTE FUNCTION protect_archive_catalog();

REVOKE ALL ON TABLE archive_documents, archive_originals, archive_document_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE archive_documents, archive_originals, archive_document_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (status) ON TABLE archive_documents, archive_originals, archive_document_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        // Não remover metadados de originais recebidos. Em uso, preservar o
        // schema e os dados; reversão física apenas antes da primeira ingestão.
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE archive_document_versions, archive_originals, archive_documents IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM archive_document_versions)
        OR EXISTS (SELECT 1 FROM archive_originals)
        OR EXISTS (SELECT 1 FROM archive_documents) THEN
        RAISE EXCEPTION 'Acervo não vazio: preserve os metadados e originais antes de reverter.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE archive_document_versions;
DROP TABLE archive_originals;
DROP TABLE archive_documents;
DROP FUNCTION protect_archive_catalog();
DROP INDEX archive_enrollment_year_scope;
DROP INDEX archive_enrollment_custody_scope;
SQL);
    }
};
