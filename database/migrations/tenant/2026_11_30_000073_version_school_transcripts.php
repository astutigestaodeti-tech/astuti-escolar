<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE issued_documents
    ADD COLUMN transcript_version integer,
    ADD COLUMN previous_transcript_id uuid REFERENCES issued_documents(id) ON DELETE RESTRICT,
    ADD COLUMN transcript_revision_reason varchar(500),
    ADD COLUMN transcript_operation_id uuid,
    ADD CONSTRAINT issued_transcript_version_check CHECK (
        (transcript_version IS NULL AND previous_transcript_id IS NULL
            AND transcript_revision_reason IS NULL AND transcript_operation_id IS NULL)
        OR (kind = 'school_transcript' AND transcript_version IS NOT NULL
            AND transcript_operation_id IS NOT NULL
            AND ((transcript_version = 1 AND previous_transcript_id IS NULL AND transcript_revision_reason IS NULL)
                OR (transcript_version > 1 AND previous_transcript_id IS NOT NULL
                    AND transcript_revision_reason IS NOT NULL AND length(btrim(transcript_revision_reason)) >= 10)))
    ),
    ADD CONSTRAINT issued_transcript_predecessor_unique UNIQUE (previous_transcript_id),
    ADD CONSTRAINT issued_transcript_operation_unique UNIQUE (transcript_operation_id);

CREATE FUNCTION guard_transcript_successor() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    previous issued_documents%ROWTYPE;
BEGIN
    IF NEW.transcript_version IS NOT NULL AND NEW.revoked_at IS NOT NULL THEN
        RAISE EXCEPTION 'Nova emissão não pode nascer revogada.' USING ERRCODE = '23514';
    END IF;
    IF NEW.previous_transcript_id IS NOT NULL THEN
        SELECT * INTO previous FROM issued_documents WHERE id = NEW.previous_transcript_id FOR UPDATE;
        IF NOT FOUND OR previous.kind <> 'school_transcript' OR previous.revoked_at IS NOT NULL
            OR previous.school_id IS DISTINCT FROM NEW.school_id OR previous.student_id IS DISTINCT FROM NEW.student_id
            OR NEW.transcript_version IS DISTINCT FROM COALESCE(previous.transcript_version, 1) + 1
            OR NEW.revoked_at IS NOT NULL OR NEW.issued_at < previous.issued_at THEN
            RAISE EXCEPTION 'Via anterior incompatível com a retificação.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER issued_transcript_successor_guard BEFORE INSERT ON issued_documents
    FOR EACH ROW EXECUTE FUNCTION guard_transcript_successor();

CREATE FUNCTION protect_transcript_version() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF OLD.kind <> 'school_transcript' THEN
        IF TG_OP = 'UPDATE' AND NEW.kind = 'school_transcript' THEN
            RAISE EXCEPTION 'Tipo do documento imutável.' USING ERRCODE = '23514';
        END IF;
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Preserve a emissão do histórico.' USING ERRCODE = '23514';
    END IF;
    IF (to_jsonb(NEW) - ARRAY['revoked_at','revoked_by','revoke_reason','updated_at'])
        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['revoked_at','revoked_by','revoke_reason','updated_at']) THEN
        RAISE EXCEPTION 'Snapshot do histórico escolar e metadados de emissão são imutáveis.' USING ERRCODE = '23514';
    END IF;
    IF OLD.revoked_at IS NOT NULL AND
        (NEW.revoked_at, NEW.revoked_by, NEW.revoke_reason) IS DISTINCT FROM (OLD.revoked_at, OLD.revoked_by, OLD.revoke_reason) THEN
        RAISE EXCEPTION 'Revogação do histórico é definitiva.' USING ERRCODE = '23514';
    END IF;
    IF NEW.revoked_at IS NOT NULL AND OLD.revoked_at IS NULL
        AND EXISTS (SELECT 1 FROM issued_documents WHERE previous_transcript_id = OLD.id) THEN
        RAISE EXCEPTION 'Via substituída não pode ser revogada.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER issued_transcript_version_immutable BEFORE UPDATE OR DELETE ON issued_documents
    FOR EACH ROW EXECUTE FUNCTION protect_transcript_version();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve as vias e suas cadeias de retificação.');
    }
};
