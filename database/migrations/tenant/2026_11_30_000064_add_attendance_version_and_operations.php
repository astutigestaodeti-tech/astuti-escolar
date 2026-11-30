<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('attendance_sessions', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1);
        });
        Schema::connection('tenant')->create('attendance_operations', function (Blueprint $table): void {
            $table->uuid('operation_id')->primary();
            $table->uuid('device_id')->nullable();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->date('attendance_date');
            $table->uuid('user_id');
            $table->string('status', 20);
            $table->unsignedInteger('known_version');
            $table->timestampTz('declared_at');
            $table->timestampTz('received_at');
            $table->unsignedInteger('result_version')->nullable();
            $table->string('result_code', 32);
            $table->unsignedSmallInteger('http_status');
            $table->index(['school_class_id', 'attendance_date']);
            $table->index(['device_id', 'received_at']);
        });
        DB::connection('tenant')->statement("ALTER TABLE attendance_operations ADD CONSTRAINT attendance_operations_status_check CHECK (status IN ('applied', 'review', 'refused'))");
        DB::connection('tenant')->statement('ALTER TABLE attendance_sessions ADD CONSTRAINT attendance_sessions_version_check CHECK (version >= 1)');
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('attendance_operations');
        Schema::connection('tenant')->table('attendance_sessions', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
