<?php

namespace App\Students;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Correção de erro não equivale a retorno de aluno. O chamador autoriza a escola e o 2FA recente. */
final class EnrollmentAdministrativeCorrection
{
    public function __construct(private readonly EnrollmentAdmission $admission) {}

    public function restore(StudentEnrollment $entry, string $version, string $reason, string $actorId): void
    {
        $reason = $this->reason($reason, $actorId);
        $this->withLocked($entry, $version, true, function (StudentEnrollment $locked) use ($reason, $actorId): void {
            if (! $locked->trashed() || $locked->status !== 'active' || $locked->ended_at !== null) {
                throw ValidationException::withMessages(['matricula' => 'Restaure somente matrícula ativa arquivada por erro. Para retorno após saída, crie outro vínculo pelo ingresso.']);
            }

            $this->admission->validateRestorationLocked($locked);
            if (! $locked->restoreWithReason($reason, $actorId)) {
                throw ValidationException::withMessages(['matricula' => 'A restauração não foi concluída.']);
            }
            app(EnrollmentAllocationHistory::class)->record($locked, 'restauracao', 'Restauração administrativa do vínculo', actor: $actorId);
        });
    }

    public function correctDeath(StudentEnrollment $entry, string $version, string $reason, string $actorId): void
    {
        $reason = $this->reason($reason, $actorId);
        $this->withLocked($entry, $version, false, function (StudentEnrollment $locked) use ($reason, $actorId): void {
            if ($locked->trashed() || $locked->status !== 'deceased' || $locked->ended_at === null
                || ($locked->started_at !== null && $locked->started_at->gt($locked->ended_at))) {
                throw ValidationException::withMessages(['matricula' => 'O óbito não está disponível para correção excepcional. Confira a situação e as datas do registro.']);
            }

            // Não reabrir a matrícula, apagar a data de saída ou alterar fontes acadêmicas.
            $date = $locked->ended_at->toDateString();
            $locked->update(['status' => StudentEnrollment::CORRECTED_DEATH]);
            app(EnrollmentAllocationHistory::class)->close($locked, $date);
            app(AuditTrail::class)->record(
                connection: 'tenant',
                action: 'enrollment.death_corrected',
                auditableType: StudentEnrollment::class,
                auditableId: $locked->id,
                before: ['status' => 'deceased', 'ended_at' => $date],
                after: ['status' => StudentEnrollment::CORRECTED_DEATH, 'ended_at' => $date, 'administrative_correction_reason' => $reason],
                userId: $actorId,
            );
        });
    }

    private function reason(string $reason, string $actorId): string
    {
        $reason = trim($reason);
        if (! Str::isUuid($actorId) || mb_strlen($reason) < 15 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Informe motivo administrativo de 15 a 1000 caracteres.']);
        }

        return $reason;
    }

    private function withLocked(StudentEnrollment $entry, string $version, bool $restoring, callable $operation): void
    {
        DB::connection('tenant')->transaction(function () use ($entry, $version, $restoring, $operation): void {
            // Mesma ordem da movimentação: turma, ano, escola, pessoa, vínculo.
            // A correção e o ingresso concorrem pela mesma trava de pessoa.
            $class = $entry->school_class_id === null ? null : SchoolClass::withTrashed()->lockForUpdate()->find($entry->school_class_id);
            $year = app(SchoolYearWriteGuard::class)->lock($entry->school_year_id, allowPlanned: true, field: 'matricula');
            $school = School::query()->where('status', 'active')->lockForUpdate()->find($entry->school_id);
            $student = Student::query()->lockForUpdate()->find($entry->student_id);
            if ($year === null || $school === null || $student === null
                || ($restoring && (! in_array($year->status, ['active', 'planned'], true)
                    || ($entry->school_class_id !== null && ($class === null || $class->trashed() || ! in_array($class->status, ['active', 'planned'], true)
                        || $class->school_id !== $entry->school_id || $class->school_year_id !== $entry->school_year_id))))) {
                throw ValidationException::withMessages(['matricula' => 'Confira primeiro a disponibilidade do aluno, escola, ano letivo e turma. Não serão restaurados registros pais automaticamente.']);
            }

            $locked = StudentEnrollment::withTrashed()->selectRaw('student_enrollments.*, xmin::text AS row_token')
                ->lockForUpdate()->findOrFail($entry->id);
            if ($locked->school_id !== $entry->school_id || $locked->student_id !== $entry->student_id
                || $locked->school_year_id !== $entry->school_year_id || $locked->school_class_id !== $entry->school_class_id
                || (string) $locked->row_token !== $version) {
                throw ValidationException::withMessages(['versao' => 'A matrícula mudou. Consulte novamente antes de confirmar a correção.']);
            }

            $operation($locked);
        }, 3);
    }
}
