<?php

namespace App\Models\Tenant;

class DescriptiveAssessment extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'student_enrollment_id', 'school_class_id', 'academic_period_id',
        'assessment_policy_id', 'revision', 'opinion', 'author_id', 'created_at',
        'reviewed_by', 'reviewed_at', 'review_reason',
    ];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'created_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }
}
