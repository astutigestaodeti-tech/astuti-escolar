<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de espera publicada na internet (LDB art. 5º, § 1º, IV; Lei 14.851/2024, art. 3º, § 2º;
 * em Santa Isabel, Lei 2.937/2019). Desligada até a gestão municipal ligar. O nome do
 * responsável legal vem ligado, como pede a Lei 14.851; o município pode deixar só o protocolo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('institution_profile', function (Blueprint $table): void {
            $table->boolean('waitlist_public')->default(false);
            $table->boolean('waitlist_public_guardian')->default(true);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('institution_profile', function (Blueprint $table): void {
            $table->dropColumn(['waitlist_public', 'waitlist_public_guardian']);
        });
    }
};
