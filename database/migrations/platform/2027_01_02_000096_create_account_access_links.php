<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E15: link de primeiro acesso ou de nova senha, gerado pela gestão municipal.
 * Guarda só o hash do código; o link aparece uma única vez na tela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->create('account_access_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('municipality_id')->constrained('municipalities')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('purpose', 16);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'used_at', 'revoked_at']);
        });
        DB::connection('platform')->statement("ALTER TABLE account_access_links ADD CONSTRAINT account_access_links_purpose_check CHECK (purpose IN ('first_access', 'reset'))");
        DB::connection('platform')->statement('ALTER TABLE account_access_links ADD CONSTRAINT account_access_links_single_end_check CHECK (used_at IS NULL OR revoked_at IS NULL)');
    }

    public function down(): void
    {
        if (DB::connection('platform')->table('account_access_links')->exists()) {
            throw new RuntimeException('Existem links de acesso registrados. Preserve o histórico.');
        }
        Schema::connection('platform')->dropIfExists('account_access_links');
    }
};
