<?php

namespace App\Auth;

use App\Academics\GradeAccess;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;

/**
 * Professor só vê as próprias turmas (Plano de prontidão, item 2).
 *
 * Vale para quem, neste município, tem apenas o perfil de professor. Quem acumula outro
 * perfil (direção, secretaria, coordenação, gestão, equipe multiprofissional etc.) continua
 * com as regras desse perfil. A atribuição vem da turma, pelo e-mail do servidor atribuído,
 * a mesma regra já usada no lançamento de notas.
 */
class TeacherClassScope
{
    /** @var array<string, bool> */
    private array $teacherOnly = [];

    public function __construct(private readonly GradeAccess $grades) {}

    public function isTeacherOnly(User $user, Municipality $municipality): bool
    {
        return $this->teacherOnly[$user->id.'|'.$municipality->id] ??= (function () use ($user, $municipality): bool {
            $roles = Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)
                ->where('status', 'active')->pluck('role')->unique()->values()->all();

            return $roles === ['teacher'];
        })();
    }

    /** @return list<string> */
    public function classIds(User $user, Municipality $municipality, School $school): array
    {
        return array_values(array_map('strval', $this->grades->assignedClassIds($user, $municipality, $school)));
    }

    public function mayOpenClass(User $user, Municipality $municipality, School $school, string $classId): bool
    {
        // Turma que não é desta escola segue para a tela, que responde "não encontrado".
        return ! $this->isTeacherOnly($user, $municipality)
            || ! SchoolClass::query()->whereKey($classId)->where('school_id', $school->id)->exists()
            || in_array($classId, $this->classIds($user, $municipality, $school), true);
    }

    public function mayOpenStudent(User $user, Municipality $municipality, School $school, string $studentId): bool
    {
        if (! $this->isTeacherOnly($user, $municipality)) {
            return true;
        }

        $atSchool = StudentEnrollment::query()->where('student_id', $studentId)->where('school_id', $school->id);
        if (! (clone $atSchool)->exists()) {
            return true; // Aluno sem vínculo nesta escola: a tela responde "não encontrado".
        }
        $classIds = $this->classIds($user, $municipality, $school);

        return $classIds !== [] && $atSchool->whereIn('school_class_id', $classIds)->exists();
    }

    public function mayOpenEnrollment(User $user, Municipality $municipality, School $school, string $enrollmentId): bool
    {
        if (! $this->isTeacherOnly($user, $municipality)) {
            return true;
        }

        $atSchool = StudentEnrollment::query()->whereKey($enrollmentId)->where('school_id', $school->id);
        if (! (clone $atSchool)->exists()) {
            return true; // Matrícula de outra escola: a tela responde "não encontrado".
        }
        $classIds = $this->classIds($user, $municipality, $school);

        return $classIds !== [] && $atSchool->whereIn('school_class_id', $classIds)->exists();
    }
}
