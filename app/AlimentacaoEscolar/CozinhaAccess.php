<?php

namespace App\AlimentacaoEscolar;

use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Escopo próprio; nunca participa do acesso escolar geral. */
final class CozinhaAccess
{
    /** @return list<string> */
    public function kitchenSchoolIds(User $user, Municipality $municipality): array
    {
        return $this->schoolIds($user, $municipality, [Membership::SCHOOL_KITCHEN]);
    }

    public function mayRead(User $user, Municipality $municipality, string $school): bool
    {
        return in_array($school, $this->schoolIds($user, $municipality, [
            Membership::SCHOOL_KITCHEN, 'school_director', 'school_secretary',
        ]), true);
    }

    public function hasKitchenMembership(User $user, Municipality $municipality): bool
    {
        return Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)
            ->where('role', Membership::SCHOOL_KITCHEN)->where('status', 'active')->exists();
    }

    private function schoolIds(User $user, Municipality $municipality, array $roles): array
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return [];
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')->whereIn('membership.role', $roles)
            ->distinct()->orderBy('scope.school_id')->pluck('scope.school_id')->all();
    }
}
