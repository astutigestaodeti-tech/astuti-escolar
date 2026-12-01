<?php

namespace App\Attendance;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentGuardian;
use App\Models\User;
use App\Students\PickupRestriction;
use Illuminate\Support\Collection;

final class AttendanceCommunication
{
    public const CHANNELS = ['phone' => 'Telefone', 'in_person' => 'Presencial', 'note' => 'Bilhete', 'email' => 'E-mail'];

    public const OUTCOMES = ['no_answer' => 'Sem contato', 'contacted' => 'Ciência', 'return_agreed' => 'Compromisso de retorno'];

    public const CLOSURE_REASONS = ['regular_return' => 'Retorno regular comprovado'];

    public const LEGAL_TRIGGER = 'ldb_12_viii';

    public function roles(User $actor, Municipality $municipality, School $school): array
    {
        return array_values(array_intersect(app(AbsenceJustificationAccess::class)->roles($actor, $municipality, $school), ['school_director', 'school_secretary']));
    }

    public function authorized(StudentGuardian $link, Collection $restrictions): bool
    {
        return ($link->is_legal_guardian || $link->is_primary_contact)
            && app(PickupRestriction::class)->allowsIn($link->student_id, $link, $restrictions);
    }

    /** Retorna somente os responsáveis da matrícula, nunca pessoas autorizadas apenas para retirada. */
    public function recipients(string $studentId): Collection
    {
        $restrictions = app(PickupRestriction::class)->activeFor([$studentId])->get($studentId, collect());

        return StudentGuardian::query()->where('student_id', $studentId)->with('guardian')->get()
            ->filter(fn (StudentGuardian $link): bool => $this->authorized($link, $restrictions))
            ->sortBy(fn (StudentGuardian $link): string => $link->guardian->full_name)->values();
    }
}
