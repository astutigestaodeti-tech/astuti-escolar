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
            $table->json('review_marks')->nullable();
        });
        DB::connection('tenant')->statement("ALTER TABLE attendance_operations ADD CONSTRAINT attendance_operations_review_marks_check CHECK (review_marks IS NULL OR status = 'review')");
    }

    public function down(): void
    {
        DB::connection('tenant')->statement('ALTER TABLE attendance_operations DROP CONSTRAINT attendance_operations_review_marks_check');
        Schema::connection('tenant')->table('attendance_operations', function (Blueprint $table): void {
            $table->dropColumn('review_marks');
        });
    }
};
