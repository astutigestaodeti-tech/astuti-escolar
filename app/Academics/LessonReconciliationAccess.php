<?php

namespace App\Academics;

use App\Models\Platform\Municipality;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;

final class LessonReconciliationAccess
{
    public function __construct(private readonly GradeAccess $grades, private readonly PedagogicalAccess $pedagogical) {}

    public function school(User $user, Municipality $municipality, School $school): bool
    {
        return $this->grades->isManagement($user, $municipality, $school)
            || $this->pedagogical->directs($user, $municipality, $school);
    }

    /** Null = todos os componentes; [] = sem acesso. Atribuição encerrada não dá consulta. */
    public function components(User $user, Municipality $municipality, School $school, SchoolClass $class): ?array
    {
        if ($class->school_id !== $school->id || $class->status !== 'active') {
            return [];
        }
        if ($this->school($user, $municipality, $school)) {
            return null;
        }
        if (! $this->grades->isAssignedTeacher($user, $municipality, $school, $class)) {
            return [];
        }

        return ClassTeacherAssignment::query()->join('staff_members as staff', 'staff.id', '=', 'class_teacher_assignments.staff_member_id')
            ->where('class_teacher_assignments.school_class_id', $class->id)
            ->where('staff.school_id', $school->id)->where('staff.role', 'teacher')->where('staff.status', 'active')->whereNull('staff.deleted_at')
            ->whereRaw('lower(btrim(staff.institutional_email)) = ?', [mb_strtolower(trim($user->email))])
            ->whereDate('class_teacher_assignments.starts_on', '<=', today()->toDateString())
            ->where(fn ($query) => $query->whereNull('class_teacher_assignments.ends_on')->orWhereDate('class_teacher_assignments.ends_on', '>=', today()->toDateString()))
            ->distinct()->pluck('class_teacher_assignments.curricular_component_id')->all();
    }
}
