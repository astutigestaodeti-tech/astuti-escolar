<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * E06: comprovante de matrícula e termo de autorização de uso de imagem, os
 * dois em duas vias na mesma folha, com código de autenticidade.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const BEFORE = "'enrollment_declaration','school_transcript','active_search_referral','attendance_declaration','transfer_declaration','completion_declaration','completion_certificate','infant_stage_declaration'";

    private const SNAPSHOT_BEFORE = "'attendance_declaration','transfer_declaration','completion_declaration','completion_certificate','infant_stage_declaration'";

    public function up(): void
    {
        $this->constraints(self::BEFORE.",'enrollment_receipt','image_authorization'", self::SNAPSHOT_BEFORE.",'enrollment_receipt','image_authorization'");
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('LOCK TABLE issued_documents IN ACCESS EXCLUSIVE MODE');
        if ($db->table('issued_documents')->whereIn('kind', ['enrollment_receipt', 'image_authorization'])->exists()) {
            throw new RuntimeException('Há comprovantes ou termos emitidos; reversão recusada.');
        }
        $this->constraints(self::BEFORE, self::SNAPSHOT_BEFORE);
    }

    private function constraints(string $kinds, string $withSnapshot): void
    {
        DB::connection('tenant')->unprepared(<<<SQL
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_kind_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_kind_chk CHECK (kind IN ({$kinds}));
            ALTER TABLE issued_documents DROP CONSTRAINT issued_documents_declaration_chk;
            ALTER TABLE issued_documents ADD CONSTRAINT issued_documents_declaration_chk CHECK (
                (kind IN ({$withSnapshot}) AND declaration_snapshot IS NOT NULL AND jsonb_typeof(declaration_snapshot) = 'object' AND purpose IS NULL)
                OR (kind NOT IN ({$withSnapshot}) AND declaration_snapshot IS NULL));
            SQL);
    }
};
