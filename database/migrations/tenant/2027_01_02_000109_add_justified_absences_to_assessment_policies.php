<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Como a falta justificada entra no cálculo da frequência para o resultado
 * final e o boletim: como falta (padrão, igual a antes), como presença ou fora
 * da conta. As chamadas não mudam; só a conta da política.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('assessment_policies', function (Blueprint $table): void {
            $table->string('justified_absences', 12)->default('absence');
        });
        DB::connection('tenant')->statement("ALTER TABLE assessment_policies ADD CONSTRAINT assessment_policies_justified_absences_check CHECK (justified_absences IN ('absence', 'presence', 'excluded'))");
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        if ($db->table('assessment_policies')->where('justified_absences', '<>', 'absence')->exists()) {
            throw new RuntimeException('Há políticas que contam a falta justificada de outro jeito: preserve o histórico.');
        }
        $db->statement('ALTER TABLE assessment_policies DROP CONSTRAINT IF EXISTS assessment_policies_justified_absences_check');
        Schema::connection('tenant')->table('assessment_policies', function (Blueprint $table): void {
            $table->dropColumn('justified_absences');
        });
    }
};
