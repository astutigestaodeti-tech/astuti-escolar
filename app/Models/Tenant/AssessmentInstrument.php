<?php

namespace App\Models\Tenant;

class AssessmentInstrument extends TenantModel
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'school_class_id', 'academic_period_id', 'curricular_component_id',
        'assessment_policy_id', 'stage_group', 'name', 'assessment_date', 'weight',
        'recorded_by', 'updated_by', 'change_reason', 'instrument_type', 'active',
    ];

    /** Tipos de avaliação parcial, na ordem da tela. */
    public const TYPES = [
        'prova' => 'Prova',
        'trabalho' => 'Trabalho',
        'apresentacao' => 'Apresentação',
        'atividade' => 'Atividade',
        'participacao' => 'Participação',
        'pesquisa' => 'Pesquisa',
        'outro' => 'Outro',
    ];

    protected function casts(): array
    {
        return ['assessment_date' => 'date', 'weight' => 'decimal:2', 'active' => 'boolean'];
    }
}
