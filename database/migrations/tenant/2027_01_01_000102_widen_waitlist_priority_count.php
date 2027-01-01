<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lista de espera: com os critérios de CadÚnico e família monoparental (Lei 14.851/2024,
 * art. 3º, §§ 3º e 4º), um pedido pode ter mais de 4 critérios. A contagem passa a aceitar até 10.
 * Nenhum dado existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE waitlist_requests DROP CONSTRAINT IF EXISTS waitlist_requests_priority_chk');
        $db->statement('ALTER TABLE waitlist_requests ADD CONSTRAINT waitlist_requests_priority_chk CHECK (priority_count BETWEEN 0 AND 10)');
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE waitlist_requests DROP CONSTRAINT IF EXISTS waitlist_requests_priority_chk');
        $db->statement('ALTER TABLE waitlist_requests ADD CONSTRAINT waitlist_requests_priority_chk CHECK (priority_count BETWEEN 0 AND 4)');
    }
};
