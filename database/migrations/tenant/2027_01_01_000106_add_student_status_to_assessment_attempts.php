<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Situação do aluno na avaliação parcial: normal, não compareceu ou dispensado.
 * Quem não compareceu ou foi dispensado fica sem nota naquela avaliação e ela não
 * entra na média dele (ausência não é zero). Coluna nova e vazia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('assessment_attempts', function (Blueprint $table): void {
            $table->string('student_status', 16)->nullable();
        });
        DB::connection('tenant')->statement("ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_student_status_check CHECK (student_status IS NULL OR (kind = 'instrument' AND (student_status = 'normal' OR (student_status IN ('nao_compareceu', 'dispensado') AND grade IS NULL))))");
    }

    public function down(): void
    {
        DB::connection('tenant')->statement('ALTER TABLE assessment_attempts DROP CONSTRAINT IF EXISTS assessment_attempts_student_status_check');
        Schema::connection('tenant')->table('assessment_attempts', function (Blueprint $table): void {
            $table->dropColumn('student_status');
        });
    }
};
