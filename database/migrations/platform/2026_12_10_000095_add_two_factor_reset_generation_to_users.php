<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('users', function (Blueprint $table): void {
            $table->uuid('two_factor_reset_generation')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::connection('platform')->table('users')->whereNotNull('two_factor_reset_generation')->exists()) {
            throw new RuntimeException('Existem redefinições de segundo fator. Preserve a revogação das sessões.');
        }

        Schema::connection('platform')->table('users', function (Blueprint $table): void {
            $table->dropColumn('two_factor_reset_generation');
        });
    }
};
