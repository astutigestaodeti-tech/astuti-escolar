<?php

namespace App\Models\Tenant;

class AttendanceOperation extends TenantModel
{
    protected $primaryKey = 'operation_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'operation_id', 'device_id', 'school_class_id', 'attendance_date', 'user_id', 'status',
        'known_version', 'declared_at', 'received_at', 'result_version', 'result_code', 'http_status', 'review_marks',
        'resolved_by', 'resolved_at', 'resolution_reason',
    ];

    protected $hidden = ['review_marks', 'resolution_reason'];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'declared_at' => 'datetime',
            'received_at' => 'datetime',
            'known_version' => 'integer',
            'result_version' => 'integer',
            'http_status' => 'integer',
            'review_marks' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function getAttributesWithoutReviewMarks(): array
    {
        $attributes = $this->getAttributes();
        unset($attributes['review_marks']);

        return $attributes;
    }

    public function result(): array
    {
        // O recibo original permanece idempotente, inclusive se a direção já resolveu a operação.
        $result = $this->only(['operation_id', 'status', 'result_version', 'result_code']);
        if (in_array($this->status, ['resolved_applied', 'resolved_discarded'], true)) {
            $result['status'] = 'review';
        }

        return $result;
    }
}
