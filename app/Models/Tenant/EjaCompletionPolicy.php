<?php

namespace App\Models\Tenant;

final class EjaCompletionPolicy extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'version',
        'inep_stage_code',
        'required_minutes',
        'confirmation_role',
        'normative_reference',
        'curricular_requirements',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'inep_stage_code' => 'integer',
            'required_minutes' => 'integer',
            'curricular_requirements' => 'array',
            'recorded_at' => 'datetime',
        ];
    }
}
