<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('attendance_operations', function (Blueprint $table): void {
            $table->json('review_marks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('attendance_operations', function (Blueprint $table): void {
            $table->dropColumn('review_marks');
        });
    }
};
