<?php

namespace App\Models\Tenant;

final class StudentEjaCompletionVersion extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'student_id',
        'school_id',
        'school_year_id',
        'student_enrollment_id',
        'policy_id',
        'inep_stage_code',
        'version',
        'previous_version_id',
        'decision',
        'required_minutes',
        'recognized_minutes',
        'completed_on',
        'recognized_units',
        'evidence_sha256',
        'reason_code',
        'confirmed_by',
    ];

    protected function casts(): array
    {
        return [
            'inep_stage_code' => 'integer',
            'version' => 'integer',
            'previous_version_number' => 'integer',
            'required_minutes' => 'integer',
            'recognized_minutes' => 'integer',
            'completed_on' => 'date',
            'recognized_units' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }
}
