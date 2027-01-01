<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prazos do diário por período: data limite para lançar a chamada e o conteúdo das
 * aulas. Depois do prazo, só a direção registra, com motivo (como período fechado).
 * Só acrescenta colunas vazias; nada existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('academic_periods', function (Blueprint $table): void {
            $table->date('attendance_due_on')->nullable();
            $table->date('content_due_on')->nullable();
        });
        DB::connection('tenant')->statement('ALTER TABLE academic_periods ADD CONSTRAINT academic_periods_diary_due_chk CHECK ((attendance_due_on IS NULL OR attendance_due_on >= starts_on) AND (content_due_on IS NULL OR content_due_on >= starts_on))');
    }

    public function down(): void
    {
        DB::connection('tenant')->statement('ALTER TABLE academic_periods DROP CONSTRAINT IF EXISTS academic_periods_diary_due_chk');
        Schema::connection('tenant')->table('academic_periods', function (Blueprint $table): void {
            $table->dropColumn(['attendance_due_on', 'content_due_on']);
        });
    }
};
