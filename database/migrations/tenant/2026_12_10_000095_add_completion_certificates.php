<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_kind_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_kind_chk
                CHECK (kind IN ('enrollment_declaration','school_transcript','active_search_referral','attendance_declaration','transfer_declaration','completion_declaration','completion_certificate','infant_stage_declaration'));
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_declaration_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_declaration_chk CHECK (
                (kind IN ('attendance_declaration','transfer_declaration','completion_declaration','completion_certificate','infant_stage_declaration')
                    AND declaration_snapshot IS NOT NULL AND jsonb_typeof(declaration_snapshot) = 'object' AND purpose IS NULL)
                OR (kind NOT IN ('attendance_declaration','transfer_declaration','completion_declaration','completion_certificate','infant_stage_declaration')
                    AND declaration_snapshot IS NULL));
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_certificate_chk CHECK (
                kind NOT IN ('completion_certificate','infant_stage_declaration') OR
                COALESCE(jsonb_typeof(declaration_snapshot->'payload') = 'object'
                    AND jsonb_typeof(declaration_snapshot->'sha256') = 'string'
                    AND declaration_snapshot->>'sha256' ~ '^[0-9a-f]{64}$', false));

            CREATE FUNCTION guard_completion_certificate() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.kind IN ('completion_certificate','infant_stage_declaration') AND NEW.revoked_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Certificado não pode nascer revogado';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF OLD.kind IN ('completion_certificate','infant_stage_declaration') THEN
                        RAISE EXCEPTION 'Certificado emitido não pode ser excluído';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.kind IN ('completion_certificate','infant_stage_declaration') OR NEW.kind IN ('completion_certificate','infant_stage_declaration') THEN
                    IF (to_jsonb(OLD) - ARRAY['revoked_at','revoked_by','revoke_reason','updated_at'])
                        IS DISTINCT FROM (to_jsonb(NEW) - ARRAY['revoked_at','revoked_by','revoke_reason','updated_at'])
                        OR (OLD.revoked_at IS NOT NULL AND
                            ROW(OLD.revoked_at,OLD.revoked_by,OLD.revoke_reason) IS DISTINCT FROM ROW(NEW.revoked_at,NEW.revoked_by,NEW.revoke_reason))
                    THEN RAISE EXCEPTION 'Certificado emitido é imutável'; END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER completion_certificate_immutable BEFORE INSERT OR UPDATE OR DELETE ON issued_documents
                FOR EACH ROW EXECUTE FUNCTION guard_completion_certificate();
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
                    GRANT SELECT, INSERT, UPDATE ON issued_documents TO astuti_aplicacao;
                END IF;
            END $$;
            SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('LOCK TABLE issued_documents IN ACCESS EXCLUSIVE MODE');
        if ($db->table('issued_documents')->whereIn('kind', ['completion_certificate', 'infant_stage_declaration'])->exists()) {
            throw new RuntimeException('Há certificados emitidos; reversão recusada.');
        }

        $db->unprepared(<<<'SQL'
            DROP TRIGGER completion_certificate_immutable ON issued_documents;
            DROP FUNCTION guard_completion_certificate();
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_certificate_chk;
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_kind_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_kind_chk
                CHECK (kind IN ('enrollment_declaration','school_transcript','active_search_referral','attendance_declaration','transfer_declaration','completion_declaration'));
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_declaration_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_declaration_chk CHECK (
                (kind IN ('attendance_declaration','transfer_declaration','completion_declaration')
                    AND declaration_snapshot IS NOT NULL AND jsonb_typeof(declaration_snapshot) = 'object' AND purpose IS NULL)
                OR (kind NOT IN ('attendance_declaration','transfer_declaration','completion_declaration')
                    AND declaration_snapshot IS NULL));
            SQL);
    }
};
