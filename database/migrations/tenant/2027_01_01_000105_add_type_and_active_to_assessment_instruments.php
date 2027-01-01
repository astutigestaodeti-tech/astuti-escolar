<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Avaliações parciais: tipo da avaliação (prova, trabalho, apresentação...) e
 * situação ativa/inativa. Instrumento inativo sai da média, sem apagar as notas.
 * As colunas novas têm valor padrão; os instrumentos existentes ficam "prova" e ativos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('assessment_instruments', function (Blueprint $table): void {
            $table->string('instrument_type', 20)->default('prova');
            $table->boolean('active')->default(true);
        });
        DB::connection('tenant')->statement("ALTER TABLE assessment_instruments ADD CONSTRAINT assessment_instruments_type_check CHECK (instrument_type IN ('prova', 'trabalho', 'apresentacao', 'atividade', 'participacao', 'pesquisa', 'outro'))");
    }

    public function down(): void
    {
        DB::connection('tenant')->statement('ALTER TABLE assessment_instruments DROP CONSTRAINT IF EXISTS assessment_instruments_type_check');
        Schema::connection('tenant')->table('assessment_instruments', function (Blueprint $table): void {
            $table->dropColumn(['instrument_type', 'active']);
        });
    }
};
