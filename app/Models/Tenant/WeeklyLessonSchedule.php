<?php

namespace App\Models\Tenant;

class WeeklyLessonSchedule extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'school_class_id', 'curriculum_matrix_id', 'version', 'starts_on', 'ends_on', 'lesson_minutes', 'weekly_counts', 'created_by', 'created_at', 'reason'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'lesson_minutes' => 'integer',
            'weekly_counts' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
