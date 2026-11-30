<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Casts\Attribute;

class GradeEntry extends TenantModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'student_enrollment_id', 'school_class_id', 'academic_period_id',
        'curricular_component_id', 'grade', 'absences', 'attendance_lessons', 'attendance_from', 'attendance_to', 'recorded_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['absences' => 'integer', 'attendance_lessons' => 'integer', 'attendance_from' => 'date', 'attendance_to' => 'date'];
    }

    public static function normalizedGrade(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');

        return str_ends_with($formatted, '0') ? substr($formatted, 0, -1) : $formatted;
    }

    // Preserva a representação anterior de uma casa decimal e mantém centésimos reais.
    protected function grade(): Attribute
    {
        return Attribute::get(
            fn ($value): ?string => $value === null ? null : self::normalizedGrade((float) $value),
        );
    }
}
