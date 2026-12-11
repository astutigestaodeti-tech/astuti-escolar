<?php

namespace App\Models\Tenant;

final class StudentSocialBenefit extends TenantModel
{
    protected $table = 'student_social_benefits';

    protected $primaryKey = 'student_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'student_id',
        'nis',
        'beneficiary',
        'revision',
        'updated_by',
        'updated_at',
    ];

    protected $hidden = [
        'nis',
        'beneficiary',
    ];

    protected function casts(): array
    {
        return [
            'nis' => 'encrypted',
            'beneficiary' => 'boolean',
            'revision' => 'integer',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function maskedNis(): ?string
    {
        $nis = $this->nis;

        return $nis === null
            ? null
            : '*******'.substr($nis, -4);
    }

    public function beneficiaryLabel(): string
    {
        return match ($this->beneficiary) {
            true => 'Sim',
            false => 'Não',
            null => 'Não informado',
        };
    }
}
