<?php

namespace App\Models\Tenant;

/** Observação padrão do histórico escolar, marcada na emissão. */
class TranscriptStandardNote extends TenantModel
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'title', 'body', 'active', 'position', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'position' => 'integer'];
    }
}
