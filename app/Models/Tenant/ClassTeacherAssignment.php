<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassTeacherAssignment extends TenantModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_class_id', 'staff_member_id', 'curricular_component_id', 'subject', 'is_main', 'starts_on', 'ends_on',
    ];

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class)->withTrashed();
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(CurricularComponent::class, 'curricular_component_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class)->withTrashed();
    }
}
