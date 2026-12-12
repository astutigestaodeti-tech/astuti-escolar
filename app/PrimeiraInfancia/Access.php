<?php

namespace App\PrimeiraInfancia;

use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\User;

final class Access
{
    public const SOCIAL = 'cadunico_manager';

    public function role(User $user, Municipality $municipality): ?string
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return null;
        }

        $roles = Membership::query()->where('user_id', $user->id)
            ->where('municipality_id', $municipality->id)
            ->where('status', 'active')->pluck('role')->all();

        if (in_array('teacher', $roles, true)) {
            return null;
        }

        if (in_array('municipal_manager', $roles, true)) {
            return 'education';
        }

        return in_array(self::SOCIAL, $roles, true) ? 'social' : null;
    }
}
