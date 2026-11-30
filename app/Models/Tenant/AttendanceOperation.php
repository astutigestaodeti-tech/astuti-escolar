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
    ];

    protected $hidden = ['review_marks'];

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
        return $this->only(['operation_id', 'status', 'result_version', 'result_code']);
    }
}
