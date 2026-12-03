<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $schema->table('active_search_contacts', function (Blueprint $table): void {
            // Referência opaca, sem duplicar contato nem impedir a remoção de um vínculo.
            $table->uuid('recipient_guardian_id')->nullable();
            $table->uuid('operation_id')->nullable()->unique();
        });
        $schema->table('active_search_cases', function (Blueprint $table): void {
            $table->string('closure_reason', 32)->nullable();
        });
        $schema->table('issued_documents', function (Blueprint $table): void {
            $table->string('legal_trigger_key', 24)->nullable();
            $table->date('sent_on')->nullable();
            $table->uuid('sent_by')->nullable();
            $table->string('receipt_protocol', 64)->nullable();
            $table->date('received_on')->nullable();
            $table->uuid('received_by')->nullable();
            $table->unique(['student_id', 'snapshot_school_year', 'legal_trigger_key'], 'issued_documents_student_legal_unique');
        });
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE active_search_contacts DROP CONSTRAINT active_search_contacts_channel;
ALTER TABLE active_search_contacts ADD CONSTRAINT active_search_contacts_channel
    CHECK (channel IN ('phone', 'visit', 'message', 'in_person', 'note', 'email'));
ALTER TABLE active_search_contacts ADD CONSTRAINT active_search_contacts_recipient
    CHECK ((recipient_guardian_id IS NULL AND operation_id IS NULL)
        OR (recipient_guardian_id IS NOT NULL AND operation_id IS NOT NULL
            AND channel IN ('phone', 'in_person', 'note', 'email')
            AND outcome IN ('no_answer', 'contacted', 'return_agreed')));
ALTER TABLE active_search_cases ADD CONSTRAINT active_search_case_closure_reason
    CHECK (closure_reason IS NULL OR (closure_reason = 'regular_return' AND status IN ('returned', 'closed')));
ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_legal_delivery
    CHECK (
        (legal_trigger_key IS NULL AND sent_on IS NULL AND sent_by IS NULL AND receipt_protocol IS NULL AND received_on IS NULL AND received_by IS NULL)
        OR (legal_trigger_key = 'ldb_12_viii' AND kind = 'active_search_referral'
            AND ((sent_on IS NULL AND sent_by IS NULL) OR (sent_on IS NOT NULL AND sent_by IS NOT NULL AND sent_on >= issued_at::date))
            AND ((received_on IS NULL AND received_by IS NULL AND receipt_protocol IS NULL)
                OR (sent_on IS NOT NULL AND received_on IS NOT NULL AND received_on >= sent_on
                    AND received_by IS NOT NULL AND receipt_protocol IS NOT NULL AND length(receipt_protocol) BETWEEN 1 AND 64)))
    );
CREATE FUNCTION protect_active_search_delivery() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.legal_trigger_key IS DISTINCT FROM OLD.legal_trigger_key
        OR (OLD.sent_on IS NOT NULL AND (NEW.sent_on IS DISTINCT FROM OLD.sent_on OR NEW.sent_by IS DISTINCT FROM OLD.sent_by))
        OR (OLD.received_on IS NOT NULL AND (NEW.received_on IS DISTINCT FROM OLD.received_on OR NEW.received_by IS DISTINCT FROM OLD.received_by OR NEW.receipt_protocol IS DISTINCT FROM OLD.receipt_protocol)) THEN
        RAISE EXCEPTION 'A comunicação registrada não pode ser alterada.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER active_search_delivery_immutable BEFORE UPDATE ON issued_documents
FOR EACH ROW EXECUTE FUNCTION protect_active_search_delivery();
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS active_search_delivery_immutable ON issued_documents;
DROP FUNCTION IF EXISTS protect_active_search_delivery();
ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_legal_delivery;
ALTER TABLE active_search_cases DROP CONSTRAINT active_search_case_closure_reason;
ALTER TABLE active_search_contacts DROP CONSTRAINT active_search_contacts_recipient;
ALTER TABLE active_search_contacts DROP CONSTRAINT active_search_contacts_channel;
ALTER TABLE active_search_contacts ADD CONSTRAINT active_search_contacts_channel CHECK (channel IN ('phone', 'visit', 'message'));
SQL);
        $schema = Schema::connection('tenant');
        $schema->table('issued_documents', function (Blueprint $table): void {
            $table->dropUnique('issued_documents_student_legal_unique');
            $table->dropColumn(['legal_trigger_key', 'sent_on', 'sent_by', 'receipt_protocol', 'received_on', 'received_by']);
        });
        $schema->table('active_search_cases', function (Blueprint $table): void {
            $table->dropColumn('closure_reason');
        });
        $schema->table('active_search_contacts', function (Blueprint $table): void {
            $table->dropUnique(['operation_id']);
            $table->dropColumn(['recipient_guardian_id', 'operation_id']);
        });
    }
};
