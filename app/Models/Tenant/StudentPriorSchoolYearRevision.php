<?php

namespace App\Models\Tenant;

class StudentPriorSchoolYearRevision extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'prior_school_year_id';

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'previous_revision_number' => 'integer',
            'recorded_at' => 'datetime',
            'content' => 'array',
        ];
    }
}
