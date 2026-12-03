<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('academic_year_parameters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_year_id')->unique()->constrained('school_years')->restrictOnDelete();
            $table->boolean('secretary_can_record_grades')->default(false);
            $table->uuid('updated_by');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('academic_year_parameters');
    }
};
