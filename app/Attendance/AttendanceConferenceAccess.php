<?php

namespace App\Attendance;

use App\Academics\GradeAccess;
use App\Academics\PedagogicalAccess;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AttendanceConferenceAccess
{
    public function __construct(private readonly GradeAccess $grades, private readonly PedagogicalAccess $pedagogical) {}

    public function network(User $user, Municipality $municipality): bool
    {
        return $this->grades->isMunicipalManager($user, $municipality);
    }

    public function school(User $user, Municipality $municipality, School $school): bool
    {
        return $this->network($user, $municipality) || $this->local($user, $municipality, $school);
    }

    private function local(User $user, Municipality $municipality, School $school): bool
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return false;
        }

        return $this->pedagogical->directs($user, $municipality, $school)
            || DB::connection('platform')->table('memberships as m')
                ->join('school_scopes as scope', 'scope.membership_id', '=', 'm.id')
                ->where('m.user_id', $user->id)->where('m.municipality_id', $municipality->id)
                ->where('m.status', 'active')->where('m.role', 'school_secretary')->where('scope.school_id', $school->id)->exists();
    }

    public function classroom(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        return $class->school_id === $school->id && $class->status === 'active'
            && ($this->school($user, $municipality, $school) || $this->grades->isAssignedTeacher($user, $municipality, $school, $class));
    }

    /** Gestão municipal sem perfil escolar independente recebe apenas agregados nesta consulta nova. */
    public function nominal(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        return $this->classroom($user, $municipality, $school, $class)
            && ($this->local($user, $municipality, $school) || $this->grades->isAssignedTeacher($user, $municipality, $school, $class));
    }
}
