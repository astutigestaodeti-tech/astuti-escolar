<?php

namespace App\Models\Tenant;

class AssessmentPolicy extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['reason'];

    protected $fillable = [
        'id', 'school_year_id', 'stage_group', 'version', 'compatible', 'form', 'maximum',
        'decimals', 'minimum', 'attendance_minimum', 'formula', 'weights', 'rounding',
        'concepts', 'instruments', 'parallel_recovery', 'final_recovery', 'partial_recovery', 'recovery_rule', 'justified_absences', 'recalculated', 'reason', 'created_by', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer', 'compatible' => 'boolean', 'maximum' => 'integer',
            'decimals' => 'integer', 'minimum' => 'float', 'attendance_minimum' => 'float',
            'weights' => 'array', 'concepts' => 'array', 'instruments' => 'boolean',
            'parallel_recovery' => 'boolean', 'final_recovery' => 'boolean', 'partial_recovery' => 'boolean',
            'recalculated' => 'boolean', 'created_at' => 'datetime',
        ];
    }
}
