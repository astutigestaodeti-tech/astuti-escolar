<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArchiveOriginal extends TenantModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id', 'document_id', 'school_id', 'student_id', 'storage_key', 'mime_type',
        'size_bytes', 'sha256', 'received_at', 'status',
    ];

    protected $hidden = ['storage_key', 'sha256', 'size_bytes'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'received_at' => 'datetime'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ArchiveDocument::class, 'document_id');
    }
}
