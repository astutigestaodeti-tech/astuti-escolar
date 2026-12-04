<?php

namespace App\Models\Tenant;

class ArchiveDocument extends TenantModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id', 'school_id', 'student_id', 'custody_enrollment_id', 'school_year_id', 'series',
        'source_type', 'status', 'recorded_by', 'recorded_at', 'origin_year_from', 'origin_year_until',
    ];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'origin_year_from' => 'integer', 'origin_year_until' => 'integer'];
    }
}
