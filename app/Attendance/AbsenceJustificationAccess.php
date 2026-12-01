<?php

namespace App\Attendance;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AbsenceJustificationAccess
{
    public function roles(User $user, Municipality $municipality, School $school): array
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return [];
        }

        return DB::connection('platform')->table('memberships as m')
            ->join('school_scopes as s', 's.membership_id', '=', 'm.id')
            ->where('m.user_id', $user->id)->where('m.municipality_id', $municipality->id)
            ->where('m.status', 'active')->where('s.school_id', $school->id)
            ->whereIn('m.role', ['school_director', 'school_secretary', 'school_coordinator'])->pluck('m.role')->all();
    }

    public function view(User $user, Municipality $municipality, School $school): bool
    {
        return $this->roles($user, $municipality, $school) !== [];
    }
}
