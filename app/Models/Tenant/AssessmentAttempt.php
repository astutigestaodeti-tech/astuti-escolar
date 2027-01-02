<?php

namespace App\Models\Tenant;

class AssessmentAttempt extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['reason'];

    protected $fillable = [
        'id', 'school_class_id', 'student_enrollment_id', 'academic_period_id',
        'curricular_component_id', 'assessment_policy_id', 'assessment_instrument_id',
        'stage_group', 'kind', 'target_key', 'revision', 'assessment_date', 'grade',
        'reason', 'recorded_by', 'created_at', 'student_status',
    ];

    /** Situação do aluno na avaliação parcial; sem nota quando não é "normal". */
    public const STUDENT_STATUSES = [
        'normal' => 'Normal',
        'nao_compareceu' => 'Não compareceu',
        'dispensado' => 'Dispensado',
    ];

    /** Tipos de lançamento; a recuperação da avaliação parcial usa a chave recovery:<instrumento>. */
    public const KINDS = [
        'instrument' => 'Avaliação parcial',
        'instrument_recovery' => 'Recuperação da avaliação parcial',
        'parallel' => 'Recuperação paralela',
        'final' => 'Recuperação final',
    ];

    protected function casts(): array
    {
        return ['assessment_date' => 'date', 'grade' => 'decimal:2', 'revision' => 'integer', 'created_at' => 'datetime'];
    }
}
