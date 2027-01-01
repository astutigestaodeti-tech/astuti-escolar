<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dados da Prefeitura: prefeito(a) e código IBGE do município (7 dígitos), usados no
 * relatório mensal, nas prestações de contas e nas integrações (Educacenso, TCE-SP).
 * Só acrescenta colunas vazias; nada existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('institution_profile', function (Blueprint $table): void {
            $table->string('mayor_name', 160)->nullable();
            $table->string('mayor_title', 120)->nullable();
            $table->char('ibge_code', 7)->nullable();
        });
        DB::connection('tenant')->statement("ALTER TABLE institution_profile ADD CONSTRAINT institution_profile_ibge_chk CHECK (ibge_code IS NULL OR ibge_code ~ '^[0-9]{7}$')");
    }

    public function down(): void
    {
        DB::connection('tenant')->statement('ALTER TABLE institution_profile DROP CONSTRAINT IF EXISTS institution_profile_ibge_chk');
        Schema::connection('tenant')->table('institution_profile', function (Blueprint $table): void {
            $table->dropColumn(['mayor_name', 'mayor_title', 'ibge_code']);
        });
    }
};
