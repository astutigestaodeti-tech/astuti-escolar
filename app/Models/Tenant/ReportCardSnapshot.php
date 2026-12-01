<?php

namespace App\Models\Tenant;

class ReportCardSnapshot extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'report_card_publication_id', 'student_enrollment_id', 'content'];

    protected $hidden = ['content'];

    protected function casts(): array
    {
        return ['content' => 'array'];
    }
}
