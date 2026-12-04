<?php

namespace App\Services;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\SchoolYearWriteGuard;
use App\Attendance\DailyAttendancePath;
use App\Audit\AuditTrail;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Students\EnrollmentAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Movimentação de vínculos sem exclusão física e com auditoria na mesma transação. */
class EnrollmentMovementService
{
    public function transfer(StudentEnrollment $enrollment, string $version, string $destinationId, string $date): void
    {
        $this->withLockedEnrollment($enrollment, $version, function (StudentEnrollment $locked) use ($destinationId, $date): void {
            $this->validateDate($locked, $date);

            if (strtolower($destinationId) === $locked->school_id) {
                throw ValidationException::withMessages(['escola_destino_id' => 'Escolha uma escola de destino diferente da origem.']);
            }

            $destination = School::query()->where('status', 'active')->find($destinationId);
            if ($destination === null) {
                throw ValidationException::withMessages(['escola_destino_id' => 'Escolha outra escola ativa da rede municipal.']);
            }

            if (StudentEnrollment::query()->where('student_id', $locked->student_id)
                ->where('school_id', $destination->id)->where('school_year_id', $locked->school_year_id)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['escola_destino_id' => 'O aluno já possui matrícula ativa na escola de destino.']);
            }

            $locked->fill(['status' => 'transferred', 'ended_at' => $date]);
            $locked->save();
            app(EnrollmentAllocationHistory::class)->close($locked, $date);

            $newEnrollment = app(EnrollmentAdmission::class)->transferLocked($locked, $destination->id, $date);
            app(AuditTrail::class)->record('tenant', 'enrollment.internal_transfer_linked', StudentEnrollment::class,
                $newEnrollment->id, null, ['source_enrollment_id' => $locked->id, 'destination_enrollment_id' => $newEnrollment->id, 'transfer_date' => $date]);
        }, $destinationId);
    }

    public function end(StudentEnrollment $enrollment, string $version, string $status, string $date, ?string $destinationNote): void
    {
        $this->withLockedEnrollment($enrollment, $version, function (StudentEnrollment $locked) use ($status, $date, $destinationNote): void {
            $this->validateDate($locked, $date);

            if (! in_array($status, ['left_network', 'abandoned', 'deceased'], true)) {
                throw ValidationException::withMessages(['situacao' => 'Escolha um motivo de encerramento permitido.']);
            }

            $locked->fill([
                'status' => $status,
                'ended_at' => $date,
            ]);
            $locked->save();
            app(EnrollmentAllocationHistory::class)->close($locked, $date);

            // O texto livre pertence ao registro auxiliar, não à matrícula:
            // somente status e ended_at mudam no vínculo acadêmico.
            if ($status === 'left_network' && $destinationNote !== null && trim($destinationNote) !== '') {
                $destinationName = trim($destinationNote);
                DB::connection('tenant')->table('student_enrollment_destinations')->insert([
                    'enrollment_id' => $locked->id,
                    'destination_name' => $destinationName,
                    'created_at' => now(),
                ]);

                app(AuditTrail::class)->record(
                    connection: 'tenant',
                    action: 'enrollment.exit_destination_recorded',
                    auditableType: StudentEnrollment::class,
                    auditableId: $locked->id,
                    after: ['destination_note' => $destinationName],
                );
            }
        });
    }

    public function deleteRegistration(StudentEnrollment $enrollment, string $version, string $reason, string $actorId): void
    {
        $this->withLockedEnrollment($enrollment, $version, function (StudentEnrollment $locked, Student $student) use ($reason, $actorId): void {
            $locked->deleteWithReason($reason, $actorId);
            app(EnrollmentAllocationHistory::class)->close($locked, today()->toDateString());

            // Não arquivar a pessoa quando ainda existir qualquer outro vínculo,
            // inclusive concluído, abandonado ou transferido.
            if (! StudentEnrollment::query()->where('student_id', $student->id)->exists()) {
                $student->deleteWithReason($reason, $actorId);
            }
        });
    }

    /** Serializa operações da mesma criança e recusa formulários desatualizados. */
    private function withLockedEnrollment(StudentEnrollment $enrollment, string $version, callable $operation, ?string $destinationId = null): void
    {
        DB::connection('tenant')->transaction(function () use ($enrollment, $version, $operation, $destinationId): void {
            // Turma antes de ano, escolas em ordem estável, pessoa antes
            // do vínculo; rechecagem do xmin após todos os locks.
            if ($enrollment->school_class_id !== null) {
                SchoolClass::query()->withTrashed()->whereKey($enrollment->school_class_id)->lockForUpdate()->firstOrFail();
            }
            app(SchoolYearWriteGuard::class)->lock($enrollment->school_year_id, allowPlanned: true, field: 'versao');
            School::query()->whereIn('id', array_unique(array_filter([$enrollment->school_id, $destinationId])))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $student = Student::query()->lockForUpdate()->findOrFail($enrollment->student_id);
            $locked = StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')
                ->lockForUpdate()->findOrFail($enrollment->id);

            if ($locked->status !== 'active'
                || $locked->student_id !== $enrollment->student_id
                || $locked->school_id !== $enrollment->school_id
                || $locked->school_year_id !== $enrollment->school_year_id
                || $locked->school_class_id !== $enrollment->school_class_id
                || (string) $locked->row_token !== $version) {
                throw ValidationException::withMessages([
                    'versao' => 'A matrícula foi alterada por outra pessoa. Abra a ficha novamente antes de continuar.',
                ]);
            }

            $operation($locked, $student);
        }, 3);
    }

    private function validateDate(StudentEnrollment $enrollment, string $date): void
    {
        $year = $enrollment->schoolYear;

        if ($year === null || $date < $year->start_date->format('Y-m-d') || $date > $year->end_date->format('Y-m-d')
            || ($enrollment->started_at !== null && $date < $enrollment->started_at->format('Y-m-d'))) {
            throw ValidationException::withMessages([
                'data' => 'A data precisa estar no ano letivo e não pode ser anterior ao início da matrícula.',
            ]);
        }

        $lastCall = app(DailyAttendancePath::class)->lastAcademicMarkDate($enrollment);
        if ($lastCall !== null && $lastCall > $date) {
            throw ValidationException::withMessages(['data' => 'Há chamada registrada neste vínculo depois da data pretendida. Confira a data da movimentação.']);
        }

        // Nota consolidada e parecer pertencem ao período pedagógico,
        // não ao dia em que foram digitados ou corrigidos.
        $laterGrade = GradeEntry::query()->join('academic_periods as period', 'period.id', '=', 'grade_entries.academic_period_id')
            ->where('grade_entries.student_enrollment_id', $enrollment->id)
            ->where('period.school_year_id', $enrollment->school_year_id)->where('period.starts_on', '>', $date)
            ->where(fn ($q) => $q->whereNotNull('grade_entries.grade')->orWhereNotNull('grade_entries.absences'))->exists();
        $laterAttempt = AssessmentAttempt::query()->where('student_enrollment_id', $enrollment->id)
            ->whereNotNull('grade')->where('assessment_date', '>', $date)->exists();
        $laterOpinion = DescriptiveAssessment::query()->join('academic_periods as period', 'period.id', '=', 'descriptive_assessments.academic_period_id')
            ->where('descriptive_assessments.student_enrollment_id', $enrollment->id)
            ->where('period.school_year_id', $enrollment->school_year_id)->where('period.starts_on', '>', $date)->exists();
        if ($laterGrade || $laterAttempt || $laterOpinion) {
            throw ValidationException::withMessages(['data' => 'Há nota ou avaliação registrada neste vínculo depois da data pretendida. Confira a data da movimentação.']);
        }
    }
}
