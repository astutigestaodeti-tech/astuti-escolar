<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('municipalities', function (Blueprint $table): void {
            $table->unsignedSmallInteger('diary_offline_hours')->default(72);
        });
        DB::connection('platform')->statement('ALTER TABLE municipalities ADD CONSTRAINT municipalities_diary_offline_hours_check CHECK (diary_offline_hours BETWEEN 24 AND 168)');
        Schema::connection('platform')->table('teacher_devices', function (Blueprint $table): void {
            $table->string('revoke_detail', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('teacher_devices', function (Blueprint $table): void {
            $table->dropColumn('revoke_detail');
        });
        DB::connection('platform')->statement('ALTER TABLE municipalities DROP CONSTRAINT municipalities_diary_offline_hours_check');
        Schema::connection('platform')->table('municipalities', function (Blueprint $table): void {
            $table->dropColumn('diary_offline_hours');
        });
    }
};
