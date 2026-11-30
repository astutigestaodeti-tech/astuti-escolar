<?php

namespace App\Models\Tenant;

class AcademicYearParameter extends TenantModel
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'school_year_id', 'secretary_can_record_grades', 'updated_by'];

    protected function casts(): array
    {
        return ['secretary_can_record_grades' => 'boolean'];
    }

    public static function secretaryCanRecordGrades(string $yearId): bool
    {
        return self::query()->where('school_year_id', $yearId)->first()?->secretary_can_record_grades ?? false;
    }
}
