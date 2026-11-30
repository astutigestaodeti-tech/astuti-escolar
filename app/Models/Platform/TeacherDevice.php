<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

class TeacherDevice extends Model
{
    protected $connection = 'platform';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id', 'user_id', 'municipality_id', 'name', 'key_hash', 'created_at', 'last_synced_at',
        'offline_valid_until', 'revoked_at', 'revoked_by', 'revoke_reason',
    ];

    protected $hidden = ['key_hash', 'revoke_detail'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'offline_valid_until' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
