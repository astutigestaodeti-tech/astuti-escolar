<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

class Membership extends Model
{
    public const PNAE_NUTRITIONIST = 'pnae_nutritionist';

    public const SCHOOL_KITCHEN = 'school_kitchen';

    protected $connection = 'platform';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'municipality_id',
        'role',
        'status',
    ];
}
