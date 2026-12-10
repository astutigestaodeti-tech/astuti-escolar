<?php

namespace App\Academics;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Carbon;

final class LessonAccess
{
    public function __construct(private readonly GradeAccess $grades, private readonly PedagogicalAccess $pedagogical) {}

    /** Chamada e conteúdo: secretaria municipal/escolar só consulta. */
    public function forClass(User $user, Municipality $municipality, School $school, SchoolClass $class, ?Carbon $date = null): array
    {
        $director = $this->pedagogical->directs($user, $municipality, $school);
        $teacher = ! $director && $this->grades->isAssignedTeacher($user, $municipality, $school, $class);

        return [
            'view' => $director || $teacher || $this->grades->isManagement($user, $municipality, $school),
            'write' => $director || ($teacher && ($date === null || $this->grades->isAssignedTeacher($user, $municipality, $school, $class, $date))),
            'director' => $director,
        ];
    }

    /** Escopo nominal de notas e boletim, reavaliado a cada requisição. */
    public function canViewGrades(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        return $class->school_id === $school->id && $class->status === 'active'
            && $this->grades->supportsAssessment($class)
            && $this->forClass($user, $municipality, $school, $class)['view'];
    }

    /** Parecer coletivo: somente gestão, direção/coordenação ou docente atribuído.
     * A educação infantil também pode ter parecer, embora não tenha grade de notas.
     */
    public function canViewOpinions(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        return $class->school_id === $school->id && $class->status === 'active'
            && ($this->pedagogical->directs($user, $municipality, $school)
                || $this->grades->isMunicipalManager($user, $municipality)
                || $this->grades->isAssignedTeacher($user, $municipality, $school, $class));
    }

    public function canViewReport(User $user, Municipality $municipality, School $school, StudentEnrollment $enrollment): bool
    {
        $class = $enrollment->schoolClass;

        return $enrollment->status === 'active' && $enrollment->school_id === $school->id
            && $class !== null && $class->school_id === $school->id && $class->school_year_id === $enrollment->school_year_id
            && $class->status === 'active' && $this->grades->supportsReport($enrollment)
            && $this->forClass($user, $municipality, $school, $class)['view'];
    }

    /** A opção da secretaria não amplia a permissão de correção nem a dos outros fluxos. */
    public function forGrades(User $user, Municipality $municipality, School $school, SchoolClass $class): array
    {
        $permissions = $this->forClass($user, $municipality, $school, $class);
        $secretary = ! $permissions['write'] && $this->grades->secretaryMayRecordGrades($user, $municipality, $school, $class);

        return [...$permissions, 'write' => $permissions['write'] || $secretary, 'secretary' => $secretary];
    }
}
