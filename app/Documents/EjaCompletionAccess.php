<?php

namespace App\Documents;

use App\Models\Platform\Municipality;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class EjaCompletionAccess
{
    public function view(
        User $user,
        School $school,
        Municipality $municipality,
    ): bool {
        return $this->hasRole(
            $user,
            $school,
            $municipality,
            ['school_director', 'school_secretary']
        );
    }

    public function confirm(
        User $user,
        School $school,
        Municipality $municipality,
    ): bool {
        if (! $this->view($user, $school, $municipality)) {
            return false;
        }

        $policy = EjaCompletionPolicy::query()
            ->orderByDesc('version')
            ->first();

        return $policy !== null
            && $this->confirmUnderPolicy(
                $user,
                $school,
                $municipality,
                $policy
            );
    }

    public function confirmUnderPolicy(
        User $user,
        School $school,
        Municipality $municipality,
        EjaCompletionPolicy $policy,
    ): bool {
        $roles = match ($policy->confirmation_role) {
            'school_director' => ['school_director'],
            'school_secretary' => ['school_secretary'],
            'both' => ['school_director', 'school_secretary'],
            default => [],
        };

        return $this->hasRole(
            $user,
            $school,
            $municipality,
            $roles
        );
    }

    private function hasRole(
        User $user,
        School $school,
        Municipality $municipality,
        array $roles,
    ): bool {
        if ($roles === []
            || $user->status !== 'active'
            || $municipality->status !== 'active'
            || $school->status !== 'active'
            || $school->trashed()
            || app(TenantContext::class)->current()?->id !== $municipality->id) {
            return false;
        }

        // Verifica a vinculação municipal da instância recebida.
        $school->getConnectionName();

        return DB::connection('platform')
            ->table('memberships as membership')
            ->join(
                'school_scopes as scope',
                'scope.membership_id',
                '=',
                'membership.id'
            )
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->whereIn('membership.role', $roles)
            ->where('scope.school_id', $school->id)
            ->exists();
    }
}
