<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Observações padrão do histórico escolar, escritas pela Secretaria e marcadas
 * na emissão. Não se apagam: saem da lista quando desativadas, e cada via
 * emitida guarda o texto como estava.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('transcript_standard_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title', 80);
            $table->text('body');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->uuid('created_by');
            $table->uuid('updated_by');
            $table->timestamps();
        });
        DB::connection('tenant')->statement('ALTER TABLE transcript_standard_notes ADD CONSTRAINT transcript_standard_notes_body_check CHECK (char_length(body) BETWEEN 10 AND 600)');
    }

    public function down(): void
    {
        if (DB::connection('tenant')->table('transcript_standard_notes')->exists()) {
            throw new RuntimeException('Há observações padrão cadastradas: preserve o histórico.');
        }
        Schema::connection('tenant')->dropIfExists('transcript_standard_notes');
    }
};
