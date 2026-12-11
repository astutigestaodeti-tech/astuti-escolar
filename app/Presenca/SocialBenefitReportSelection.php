<?php

namespace App\Presenca;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\SocialBenefitAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class SocialBenefitReportSelection
{
    public function __construct(
        private readonly SocialBenefitAccess $access,
        private readonly TwoFactorSession $twoFactor,
    ) {}

    public function allowed(
        Request $request,
        Municipality $municipality,
        ?School $school,
    ): bool {
        $actor = $request->user()?->fresh();

        return $actor instanceof User
            && $this->access->allows(
                $actor,
                $municipality,
                $school,
            )
            && $this->twoFactor->isRecentlyVerifiedWithoutBypass(
                $request,
                $actor,
            );
    }

    /**
     * Retorna exclusivamente identificadores internos e NIS mascarados.
     *
     * Não consulta fichas sociais fora dos alunos já selecionados
     * pelo relatório original.
     *
     * Para a escola, exige também vínculo ativo na unidade, evitando
     * revelar o cadastro social atual de alunos já transferidos.
     *
     * @return Collection<string, string|null>
     */
    public function select(
        Request $request,
        Municipality $municipality,
        ?School $school,
        Collection $studentIds,
    ): Collection {
        abort_unless(
            $this->allowed($request, $municipality, $school),
            403,
        );

        $result = collect();

        foreach ($studentIds->unique()->values()->chunk(1000) as $chunk) {
            $query = Student::query()
                ->whereIn('students.id', $chunk->all());

            if ($school !== null) {
                $query->whereHas(
                    'enrollments',
                    fn ($enrollments) => $enrollments
                        ->where('school_id', $school->id)
                        ->where('status', 'active'),
                );
            }

            $authorizedIds = $query->pluck('students.id');

            $profiles = StudentSocialBenefit::query()
                ->whereIn('student_id', $authorizedIds)
                ->where('beneficiary', true)
                ->get(['student_id', 'nis']);

            foreach ($profiles as $profile) {
                $result->put(
                    $profile->student_id,
                    $profile->maskedNis(),
                );
            }
        }

        abort_unless(
            $this->allowed($request, $municipality, $school),
            403,
        );

        return $result;
    }
}
