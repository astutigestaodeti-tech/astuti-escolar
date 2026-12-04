<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArchiveDocumentVersion extends TenantModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id', 'document_id', 'school_id', 'student_id', 'original_id', 'version_number',
        'received_at', 'received_by', 'source_type', 'document_date', 'digitized_on', 'reason_code', 'status',
    ];

    protected function casts(): array
    {
        return ['version_number' => 'integer', 'previous_version_number' => 'integer', 'received_at' => 'datetime', 'document_date' => 'date', 'digitized_on' => 'date'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ArchiveDocument::class, 'document_id');
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(ArchiveOriginal::class, 'original_id');
    }
}
