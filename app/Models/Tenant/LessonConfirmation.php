<?php

namespace App\Models\Tenant;

class LessonConfirmation extends TenantModel
{
    public const REASONS = [
        'teacher_absence' => 'Falta do professor',
        'school_activity' => 'Atividade da escola',
        'external_event' => 'Evento externo',
        'other' => 'Outro',
    ];

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'school_class_id', 'lesson_date', 'curricular_component_id', 'lesson_record_id',
        'given_count', 'not_given_count', 'not_given_reason', 'replacement_date', 'replacement_count',
        'teacher_assignment_id', 'taught_by', 'recorded_by', 'version', 'operation_id', 'request_sha256',
        'review_state', 'reviewed_by', 'reviewed_at', 'closed_period_correction_by', 'correction_reason', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'lesson_date' => 'date', 'replacement_date' => 'date', 'given_count' => 'integer',
            'not_given_count' => 'integer', 'replacement_count' => 'integer', 'version' => 'integer',
            'reviewed_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }
}
