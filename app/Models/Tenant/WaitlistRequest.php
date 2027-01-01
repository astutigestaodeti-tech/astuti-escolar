<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class WaitlistRequest extends TenantModel
{
    use SoftDeletes;

    public const STAGES = [
        'bercario' => 'Berçário',
        'maternal_1' => 'Maternal I',
        'maternal_2' => 'Maternal II',
        'pre_1' => 'Pré I',
        'pre_2' => 'Pré II',
    ];

    /** Meio de contato da convocação. */
    public const CALL_CHANNELS = [
        'telefone' => 'Telefone',
        'whatsapp' => 'WhatsApp',
        'email' => 'E-mail',
        'presencial' => 'Pessoalmente',
        'carta' => 'Carta ou aviso escrito',
    ];

    /** Motivo padronizado da desistência, para os relatórios; o texto livre continua obrigatório. */
    public const WITHDRAWAL_REASONS = [
        'recusou_vaga' => 'Recusou a vaga oferecida',
        'outra_escola' => 'Matriculou em outra escola',
        'mudou_cidade' => 'Mudou de cidade',
        'nao_compareceu' => 'Não compareceu no prazo da convocação',
        'nao_localizada' => 'Família não localizada',
        'outro' => 'Outro motivo',
    ];

    /** Pré-escola (4 e 5 anos) é obrigatória: LDB, arts. 4º, I, e 6º. */
    public const PRESCHOOL_STAGES = ['pre_1', 'pre_2'];

    public const STATUSES = [
        'aguardando' => 'Aguardando',
        'convocado' => 'Convocado',
        'desistiu' => 'Desistiu',
        'atendido' => 'Atendido',
    ];

    /** @return array<string, string> Critérios de prioridade (config/lista-espera.php), código => rótulo. */
    public static function priorities(): array
    {
        return array_map(fn (array $criterio): string => (string) $criterio['rotulo'], (array) config('lista-espera.criterios', []));
    }

    /** @return array<string, array{rotulo: string, base_legal: string, sigiloso: bool}> */
    public static function criteria(): array
    {
        return (array) config('lista-espera.criterios', []);
    }

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'protocol', 'child_name', 'birth_date', 'cpf', 'guardian_name',
        'guardian_phone', 'postal_code', 'address_street', 'address_number',
        'address_complement', 'address_district', 'address_city', 'address_state',
        'intake_year', 'cutoff_date', 'stage', 'desired_shift',
        'priority_criteria', 'priority_count', 'status', 'requested_at', 'created_by',
        'deleted_by', 'deletion_reason', 'student_id', 'enrollment_id',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'cutoff_date' => 'date',
            'called_at' => 'datetime',
            'call_deadline' => 'date',
            'requested_at' => 'datetime',
            'priority_criteria' => 'array',
            'priority_count' => 'integer',
            'intake_year' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    public function calledSchool(): BelongsTo
    {
        return $this->belongsTo(School::class, 'called_school_id');
    }

    public function preferences(): HasMany
    {
        return $this->hasMany(WaitlistPreference::class)->orderBy('preference_order');
    }

    public function forceDelete(): ?bool
    {
        throw new LogicException('Pedidos de vaga não podem ser excluídos fisicamente.');
    }
}
