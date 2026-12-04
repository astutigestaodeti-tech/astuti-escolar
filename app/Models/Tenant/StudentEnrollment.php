<?php

namespace App\Models\Tenant;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\Concerns\HasSchoolHistory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentEnrollment extends TenantModel
{
    use HasSchoolHistory { save as private saveWithSchoolHistory; }

    /** Encerramento administrativo de óbito lançado indevidamente, nunca uma reativação. */
    public const CORRECTED_DEATH = 'corrected_death';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'student_id',
        'school_id',
        'school_year_id',
        'school_class_id',
        'inep_stage_code',
        'other_schooling_space',
        'status',
        'started_at',
        'ended_at',
        'transport_status',
        'transport_route',
        'transport_stop',
        'transport_adapted_vehicle',
    ];

    protected function casts(): array
    {
        return ['inep_stage_code' => 'integer', 'other_schooling_space' => 'integer', 'started_at' => 'date', 'ended_at' => 'date', 'transport_adapted_vehicle' => 'boolean'];
    }

    /** Troca de turma/etapa, inclusive pelo StudentRecordController, é atômica com a alocação. */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty(['school_class_id', 'inep_stage_code'])) {
            return $this->saveWithSchoolHistory($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            // Mesma ordem do formulário: turmas em UUID antes dos locks de
            // escola/ano/pessoa/vínculo do save auditado.
            SchoolClass::query()->withTrashed()->whereIn('id', array_filter([
                $this->getOriginal('school_class_id'), $this->school_class_id,
            ]))->orderBy('id')->lockForUpdate()->get(['id']);
            $source = $this->isDirty('school_class_id') ? 'troca_turma' : 'troca_etapa';
            $saved = $this->saveWithSchoolHistory($options);
            if ($saved) {
                app(EnrollmentAllocationHistory::class)->record($this, $source, 'Alteração da alocação escolar');
            }

            return $saved;
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class)->withTrashed();
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id')->withTrashed();
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class)->withTrashed();
    }
}
