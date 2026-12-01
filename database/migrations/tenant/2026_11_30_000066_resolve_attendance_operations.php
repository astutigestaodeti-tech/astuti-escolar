<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('attendance_operations', function (Blueprint $table): void {
            $table->uuid('resolved_by')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolution_reason', 500)->nullable();
        });
        DB::connection('tenant')->statement('ALTER TABLE attendance_operations DROP CONSTRAINT attendance_operations_status_check');
        DB::connection('tenant')->statement("ALTER TABLE attendance_operations ADD CONSTRAINT attendance_operations_status_check CHECK (status IN ('applied', 'review', 'refused', 'resolved_applied', 'resolved_discarded'))");
        DB::connection('tenant')->statement("ALTER TABLE attendance_operations ADD CONSTRAINT attendance_operations_resolution_check CHECK ((status IN ('resolved_applied', 'resolved_discarded') AND resolved_by IS NOT NULL AND resolved_at IS NOT NULL AND resolution_reason IS NOT NULL AND review_marks IS NULL) OR (status IN ('applied', 'review', 'refused') AND resolved_by IS NULL AND resolved_at IS NULL AND resolution_reason IS NULL))");
    }

    public function down(): void
    {
        // Não converte resoluções em pendências sem as marcações já eliminadas.
        DB::connection('tenant')->statement('ALTER TABLE attendance_operations DROP CONSTRAINT attendance_operations_resolution_check');
        DB::connection('tenant')->statement('ALTER TABLE attendance_operations DROP CONSTRAINT attendance_operations_status_check');
        DB::connection('tenant')->statement("ALTER TABLE attendance_operations ADD CONSTRAINT attendance_operations_status_check CHECK (status IN ('applied', 'review', 'refused'))");
        Schema::connection('tenant')->table('attendance_operations', function (Blueprint $table): void {
            $table->dropColumn(['resolved_by', 'resolved_at', 'resolution_reason']);
        });
    }
};
