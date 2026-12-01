<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ExternalAssessment extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'student_enrollment_id', 'school_class_id', 'academic_period_id',
        'curricular_component_id', 'source_school', 'source_document', 'source_grade',
        'source_scale', 'recorded_by', 'created_at', 'intake_reason',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function equivalences(): HasMany
    {
        return $this->hasMany(ExternalAssessmentEquivalence::class);
    }
}
