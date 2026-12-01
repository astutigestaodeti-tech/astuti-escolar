<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ReportCardPublication extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'school_class_id', 'academic_period_id', 'version', 'published_by', 'published_at', 'sealed_at', 'reason',
    ];

    protected $hidden = ['reason'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'published_at' => 'datetime', 'sealed_at' => 'datetime'];
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ReportCardSnapshot::class);
    }
}
