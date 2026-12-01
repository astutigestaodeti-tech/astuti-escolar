<?php

namespace App\Models\Tenant;

class ExternalAssessmentEquivalence extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'external_assessment_id', 'assessment_policy_id', 'revision',
        'equivalent_grade', 'reason', 'decided_by', 'created_at',
    ];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'created_at' => 'datetime'];
    }
}
