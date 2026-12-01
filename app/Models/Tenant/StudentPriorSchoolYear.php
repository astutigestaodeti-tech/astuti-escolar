<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentPriorSchoolYear extends TenantModel
{
    use SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'student_id', 'school_year', 'school_stage', 'school_name', 'city', 'state',
        'result', 'attendance_percent', 'component_grades', 'recorded_by', 'updated_by',
        'source_type', 'source_reference', 'original_scale', 'workload_hours',
        'revision_reason', 'revision_author_name', 'confirmed_by', 'confirmed_at',
    ];

    public function revisions(): HasMany
    {
        return $this->hasMany(StudentPriorSchoolYearRevision::class, 'prior_school_year_id')->orderByDesc('revision_number');
    }

    protected function casts(): array
    {
        return [
            'school_year' => 'integer',
            'attendance_percent' => 'decimal:1',
            'component_grades' => 'array',
            'deleted_at' => 'datetime',
            'revision_number' => 'integer',
            'confirmed_at' => 'datetime',
            'workload_hours' => 'decimal:2',
        ];
    }
}
