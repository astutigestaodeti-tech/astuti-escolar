<?php

namespace App\Models\Tenant;

class CurriculumMatrix extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'school_year_id', 'inep_stage_code', 'version', 'components', 'created_by', 'created_at', 'reason'];

    protected function casts(): array
    {
        return [
            'inep_stage_code' => 'integer',
            'version' => 'integer',
            'components' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
