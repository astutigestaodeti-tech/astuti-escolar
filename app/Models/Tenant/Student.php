<?php

namespace App\Models\Tenant;

use App\Models\Tenant\Concerns\HasSchoolHistory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Student extends TenantModel
{
    use HasSchoolHistory;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'full_name', 'birth_date', 'ra',
        'address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state', 'postal_code', 'residence_zone',
        'social_name', 'sex', 'race_color', 'nationality', 'birthplace_city', 'birthplace_state', 'cpf',
        'rg_number', 'rg_issuer', 'rg_state', 'rg_issued_at', 'birth_certificate',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('not_merged', fn (Builder $query) => $query->whereNull('students.merged_into_id'));
    }

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'photo_updated_at' => 'datetime', 'rg_issued_at' => 'date', 'geo_updated_at' => 'datetime'];
    }

    /** Anos completos numa data; null sem nascimento ou com data anterior a ele. */
    public function ageOn(DateTimeInterface $date): ?int
    {
        if ($this->birth_date === null || $this->birth_date->greaterThan($date)) {
            return null;
        }

        return (int) $this->birth_date->diffInYears($date);
    }

    /** Foto de identificação com mais de 12 meses: criança muda rápido, vale atualizar. */
    public function photoIsOld(): bool
    {
        return $this->photo_path !== null && $this->photo_updated_at !== null && $this->photo_updated_at->lt(now()->subYear());
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function primaryGuardianLink(): HasOne
    {
        return $this->hasOne(StudentGuardian::class)->where('is_primary_contact', true);
    }
}
