<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de espera, parte 2: convocação com escola, prazo e meio de contato, e motivo
 * padronizado da desistência no histórico. Só acrescenta colunas vazias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('waitlist_requests', function (Blueprint $table): void {
            $table->foreignUuid('called_school_id')->nullable()->constrained('schools')->restrictOnDelete();
            $table->timestampTz('called_at')->nullable();
            $table->date('call_deadline')->nullable();
            $table->string('call_channel', 20)->nullable();
        });
        Schema::connection('tenant')->table('waitlist_status_changes', function (Blueprint $table): void {
            $table->string('reason_code', 60)->nullable();
        });
        $db = DB::connection('tenant');
        $db->statement("ALTER TABLE waitlist_requests ADD CONSTRAINT waitlist_requests_call_channel_chk CHECK (call_channel IS NULL OR call_channel IN ('telefone', 'whatsapp', 'email', 'presencial', 'carta'))");
        $db->statement('ALTER TABLE waitlist_requests ADD CONSTRAINT waitlist_requests_call_chk CHECK ((called_at IS NULL AND call_deadline IS NULL AND called_school_id IS NULL AND call_channel IS NULL) OR (called_at IS NOT NULL AND call_deadline IS NOT NULL AND called_school_id IS NOT NULL AND call_channel IS NOT NULL))');
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE waitlist_requests DROP CONSTRAINT IF EXISTS waitlist_requests_call_chk');
        $db->statement('ALTER TABLE waitlist_requests DROP CONSTRAINT IF EXISTS waitlist_requests_call_channel_chk');
        Schema::connection('tenant')->table('waitlist_status_changes', function (Blueprint $table): void {
            $table->dropColumn('reason_code');
        });
        Schema::connection('tenant')->table('waitlist_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('called_school_id');
            $table->dropColumn(['called_at', 'call_deadline', 'call_channel']);
        });
    }
};
