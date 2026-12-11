<?php

namespace App\Models\Tenant;

use App\Documents\SchoolDeclarationSnapshot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IssuedDocument extends TenantModel
{
    public const CERTIFICATES = [
        'completion_certificate' => 'Certificado de conclusão do Ensino Fundamental',
        'infant_stage_declaration' => 'Declaração de conclusão da etapa da educação infantil',
    ];

    public const DECLARATIONS = [
        'enrollment_declaration' => 'Declaração de matrícula',
        ...SchoolDeclarationSnapshot::TYPES,
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'kind', 'student_id', 'school_id', 'enrollment_id', 'verification_code',
        'issued_by', 'issued_at', 'purpose', 'revoked_at', 'revoked_by', 'revoke_reason',
        'snapshot_student_name', 'snapshot_school_name', 'snapshot_municipality_name',
        'snapshot_school_year', 'snapshot_stage', 'snapshot_class_name', 'snapshot_shift',
        'transcript_version', 'previous_transcript_id', 'transcript_revision_reason', 'transcript_operation_id',
        'transcript_snapshot', 'transcript_sha256', 'active_search_case_id', 'referral_snapshot', 'declaration_snapshot',
        'legal_trigger_key', 'sent_on', 'sent_by', 'receipt_protocol', 'received_on', 'received_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'sent_on' => 'date',
            'received_on' => 'date',
            'revoked_at' => 'datetime',
            'snapshot_school_year' => 'integer',
            'transcript_version' => 'integer',
            'transcript_snapshot' => 'array',
            'referral_snapshot' => 'array',
            'declaration_snapshot' => 'array',
        ];
    }

    public function versionNumber(): int
    {
        return $this->transcript_version ?? 1;
    }

    public function predecessor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_transcript_id');
    }

    public function successor(): HasOne
    {
        return $this->hasOne(self::class, 'previous_transcript_id');
    }

    public function transcriptStatus(): string
    {
        return $this->revoked_at !== null ? 'Revogado' : ($this->successor !== null ? 'Substituído' : 'Válido');
    }
}
