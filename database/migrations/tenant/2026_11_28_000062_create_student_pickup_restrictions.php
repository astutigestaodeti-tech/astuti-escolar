<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('student_pickup_restrictions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained('students')->restrictOnDelete();
            // Identidade do cadastro, não do vínculo; não apagar ao desvincular.
            // Sem identidade confirmada, bloquear o fluxo ordinário inteiro.
            $table->string('blocked_type', 20)->nullable();
            $table->uuid('blocked_id')->nullable();
            $table->jsonb('verified_candidates')->default('[]');
            $table->uuid('recorded_by');
            $table->timestampTz('recorded_at');
            $table->uuid('closed_by')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->index(['student_id', 'closed_at'], 'pickup_restrictions_student_active_idx');
        });

        DB::connection('tenant')->statement("ALTER TABLE student_pickup_restrictions ADD CONSTRAINT pickup_restriction_target_check CHECK ((blocked_type IS NULL AND blocked_id IS NULL) OR (blocked_type IS NOT NULL AND blocked_type IN ('guardian', 'authorization') AND blocked_id IS NOT NULL))");
        DB::connection('tenant')->statement('ALTER TABLE student_pickup_restrictions ADD CONSTRAINT pickup_restriction_closure_check CHECK ((closed_at IS NULL AND closed_by IS NULL) OR (closed_at IS NOT NULL AND closed_by IS NOT NULL AND closed_at >= recorded_at))');
        DB::connection('tenant')->statement("ALTER TABLE student_pickup_restrictions ADD CONSTRAINT pickup_restriction_candidates_check CHECK (jsonb_typeof(verified_candidates) = 'array')");
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('student_pickup_restrictions');
    }
};
