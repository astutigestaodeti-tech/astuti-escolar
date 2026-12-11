<?php

namespace App\Students;

use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class SocialBenefitAccess
{
    public function allows(
        User $user,
        Municipality $municipality,
        ?School $school = null,
    ): bool {
        if ($user->status !== 'active'
            || $municipality->status !== 'active'
            || app(TenantContext::class)->current()?->id
                !== $municipality->id) {
            return false;
        }

        if ($school !== null && $school->status !== 'active') {
            return false;
        }

        $memberships = Membership::query()
            ->where('user_id', $user->id)
            ->where('municipality_id', $municipality->id)
            ->where('status', 'active')
            ->whereIn('role', [
                'municipal_manager',
                'school_director',
                'school_secretary',
            ])
            ->get(['id', 'role']);

        $municipalIds = $memberships
            ->where('role', 'municipal_manager')
            ->pluck('id')
            ->all();

        if ($municipalIds !== []
            && DB::connection('tenant')
                ->table('social_benefit_operator_assignments')
                ->whereIn('membership_id', $municipalIds)
                ->whereNull('revoked_at')
                ->where('designated_at', '<=', now())
                ->exists()) {
            return true;
        }

        // A gestão escolar não recebe acesso à rede.
        if ($school === null) {
            return false;
        }

        $schoolMemberships = $memberships
            ->whereIn('role', [
                'school_director',
                'school_secretary',
            ])
            ->pluck('id')
            ->all();

        if ($schoolMemberships === []) {
            return false;
        }

        return DB::connection('platform')
            ->table('school_scopes')
            ->whereIn('membership_id', $schoolMemberships)
            ->where('school_id', $school->id)
            ->exists();
    }
}
