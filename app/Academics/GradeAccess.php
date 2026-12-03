<?php

namespace App\Academics;

use App\Auth\SchoolAccess;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicYearParameter;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GradeAccess
{
    public function __construct(private readonly SchoolAccess $access) {}

    public function isElementary(SchoolClass $class): bool
    {
        return Str::contains(Str::lower(Str::ascii((string) $class->stage)), 'fundamental')
            && ! Str::contains(Str::lower(Str::ascii((string) $class->stage)), 'infantil');
    }

    public function supportsAssessment(SchoolClass $class): bool
    {
        if ($this->isElementary($class)) {
            return true;
        }

        $code = AssessmentStage::classCode($class);

        // Conserva a entrada legada do fundamental; habilita os grupos
        // explicitamente identificados no Censo, sem inferir a política pelo texto.
        return in_array(AssessmentStage::group($code), ['early', 'late', 'eja'], true)
            || in_array($code, [22, 23, 56], true);
    }

    public function supportsReport(StudentEnrollment $enrollment): bool
    {
        $class = $enrollment->schoolClass;

        return $class !== null && ($this->supportsAssessment($class)
            || AssessmentStage::forEnrollment(AssessmentStage::classCode($class), $enrollment) === 'infant');
    }

    /** Vínculos elegíveis ao boletim; a autorização do usuário é aplicada pelo LessonAccess. */
    public function reportEnrollments(Collection $enrollments, School $school): Collection
    {
        return $enrollments->filter(fn (StudentEnrollment $item): bool => $item->status === 'active'
            && $item->school_id === $school->id && $item->schoolClass !== null
            && $item->schoolClass->school_id === $school->id
            && $item->schoolClass->school_year_id === $item->school_year_id
            && $item->schoolClass->status === 'active' && $item->schoolYear !== null
            && $this->supportsReport($item))
            ->sortBy('id')
            ->sortByDesc(fn (StudentEnrollment $item): int => (int) $item->schoolYear->year)
            ->values();
    }

    /** A seleção explícita nunca ultrapassa os vínculos que este serviço considera elegíveis. */
    public function reportEnrollment(Collection $enrollments, School $school, ?string $selectedId = null): ?StudentEnrollment
    {
        $eligible = $this->reportEnrollments($enrollments, $school);
        if ($selectedId !== null) {
            return $eligible->firstWhere('id', $selectedId);
        }

        if ($eligible->count() === 1) {
            $only = $eligible->first();

            return SchoolYearReference::forYear($only->schoolYear)->type === SchoolYearReference::PLANNING
                ? null : $only;
        }

        $reference = SchoolYearReference::current();
        if ($reference->year === null || $reference->type === SchoolYearReference::PLANNING) {
            return null;
        }

        return $eligible->firstWhere('school_year_id', $reference->year->id);
    }

    public function isSchoolDirector(User $user, Municipality $municipality, School $school): bool
    {
        return $user->status === 'active' && $municipality->status === 'active'
            && DB::connection('platform')->table('memberships as m')
                ->join('school_scopes as scope', 'scope.membership_id', '=', 'm.id')
                ->where('m.user_id', $user->id)->where('m.municipality_id', $municipality->id)
                ->where('m.status', 'active')->where('m.role', 'school_director')->where('scope.school_id', $school->id)->exists();
    }

    public function isMunicipalManager(User $user, Municipality $municipality): bool
    {
        return $this->access->managesMunicipality($user, $municipality);
    }

    public function isManagement(User $user, Municipality $municipality, School $school): bool
    {
        return $this->access->mayManageSchool($user, $municipality, $school->id);
    }

    public function isAssignedTeacher(
        User $user,
        Municipality $municipality,
        School $school,
        SchoolClass $class,
        ?Carbon $date = null,
    ): bool {
        return $class->school_id === $school->id
            && in_array($class->id, $this->assignedClassIds($user, $municipality, $school, $date), true);
    }

    /** @return list<string> Atribuições vigentes, sem consulta por turma. */
    public function assignedClassIds(User $user, Municipality $municipality, School $school, ?Carbon $date = null): array
    {
        if ($user->status !== 'active' || $municipality->status !== 'active'
            || ! $this->access->maySeeSchool($user, $municipality, $school->id)) {
            return [];
        }

        $teacherMembership = DB::connection('platform')->table('memberships as vinculo')
            ->join('school_scopes as escopo', 'escopo.membership_id', '=', 'vinculo.id')
            ->where('vinculo.user_id', $user->id)
            ->where('vinculo.municipality_id', $municipality->id)
            ->where('vinculo.status', 'active')
            ->where('vinculo.role', 'teacher')
            ->where('escopo.school_id', $school->id)
            ->exists();

        if (! $teacherMembership || ! is_string($user->email) || trim($user->email) === '') {
            return [];
        }

        $today = today();
        $date ??= $today;
        $firstDay = min($today->toDateString(), $date->toDateString());
        $lastDay = max($today->toDateString(), $date->toDateString());

        return ClassTeacherAssignment::query()
            ->join('staff_members as servidor', 'servidor.id', '=', 'class_teacher_assignments.staff_member_id')
            ->where('servidor.school_id', $school->id)
            ->where('servidor.status', 'active')
            ->where('servidor.role', 'teacher')
            ->whereNull('servidor.deleted_at')
            ->whereRaw('lower(btrim(servidor.institutional_email)) = ?', [mb_strtolower(trim($user->email))])
            ->whereDate('class_teacher_assignments.starts_on', '<=', $firstDay)
            ->where(function ($query) use ($lastDay): void {
                $query->whereNull('class_teacher_assignments.ends_on')
                    ->orWhereDate('class_teacher_assignments.ends_on', '>=', $lastDay);
            })
            ->distinct()->pluck('class_teacher_assignments.school_class_id')->all();
    }

    /** Permissão opcional exclusivamente para lançamento normal de notas. */
    public function secretaryMayRecordGrades(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        if ($class->school_id !== $school->id || ! $this->supportsAssessment($class)
            || $user->status !== 'active' || $municipality->status !== 'active'
            || ! $this->access->maySeeSchool($user, $municipality, $school->id)) {
            return false;
        }

        return DB::connection('platform')->table('memberships as vinculo')
            ->join('school_scopes as escopo', 'escopo.membership_id', '=', 'vinculo.id')
            ->where('vinculo.user_id', $user->id)
            ->where('vinculo.municipality_id', $municipality->id)
            ->where('vinculo.status', 'active')
            ->where('vinculo.role', 'school_secretary')
            ->where('escopo.school_id', $school->id)
            ->exists() && AcademicYearParameter::secretaryCanRecordGrades($class->school_year_id);
    }

    public function canWrite(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        return $this->isElementary($class) && (
            $this->isManagement($user, $municipality, $school)
            || $this->isAssignedTeacher($user, $municipality, $school, $class)
        );
    }
}
