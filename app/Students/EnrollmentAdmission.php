<?php

namespace App\Students;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Guarda dos ingressos do #257. Não muda as janelas do legado nem a leitura de
 * frequência. Ordem: criação de identidade (quando necessária) antes de qualquer
 * lock de domínio; escola/ano quando exigidos pelo fluxo; pessoa antes de
 * consultar/criar vínculos. Nunca obter a trava de identidade depois da pessoa.
 * Importação e fila conservam suas travas próprias antes de criar a nova pessoa.
 */
final class EnrollmentAdmission
{
    public function __construct(private readonly EnrollmentEligibility $eligibility) {}

    /** Serializa os três canais que podem criar uma pessoa, inclusive sem RA/CPF. */
    public function lockIdentityCreation(): void
    {
        $this->requireTransaction();
        DB::connection('tenant')->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['astuti-ingresso-identidade']);
    }

    /** Para os writers que já estão dentro da transação de cadastro/auditoria. */
    public function create(array $attributes): StudentEnrollment
    {
        $this->requireTransaction();
        Student::query()->lockForUpdate()->findOrFail($attributes['student_id']);

        return $this->createLocked($attributes);
    }

    /**
     * O UUID da operação é o próprio UUID da matrícula. Reenvio idêntico não
     * grava nem audita novamente; um UUID usado para outra finalidade é recusado.
     */
    public function existing(string $studentId, string $schoolId, string $yearId, string $start, string $operationId): StudentEnrollment
    {
        return DB::connection('tenant')->transaction(function () use ($studentId, $schoolId, $yearId, $start, $operationId): StudentEnrollment {
            $year = SchoolYear::query()->whereIn('status', ['active', 'planned'])->lockForShare()->find($yearId);
            $school = School::query()->where('status', 'active')->lockForShare()->find($schoolId);
            if ($year === null || $school === null || $start < $year->start_date->toDateString() || $start > $year->end_date->toDateString()) {
                throw ValidationException::withMessages(['started_at' => 'Escolha uma escola e um ano disponíveis, com data de início dentro do ano letivo.']);
            }

            Student::query()->lockForUpdate()->findOrFail($studentId);
            $previous = StudentEnrollment::withTrashed()->find($operationId);
            if ($previous !== null) {
                if (! $previous->trashed() && $previous->student_id === $studentId && $previous->school_id === $schoolId
                    && $previous->school_year_id === $yearId && $previous->status === 'active'
                    && $previous->started_at?->toDateString() === $start && $previous->ended_at === null) {
                    return $previous;
                }

                throw ValidationException::withMessages(['matricula' => 'Esta confirmação já foi utilizada ou mudou. Consulte novamente.']);
            }

            return $this->createLocked([
                'id' => $operationId, 'student_id' => $studentId, 'school_id' => $schoolId,
                'school_year_id' => $yearId, 'started_at' => $start, 'status' => 'active',
            ]);
        }, 3);
    }

    private function createLocked(array $attributes): StudentEnrollment
    {
        $start = $attributes['started_at'] ?? null;
        $candidate = $this->eligibility->candidate($attributes['student_id'], $attributes['school_id'], $attributes['school_year_id'],
            $attributes['school_class_id'] ?? null, $start, null);
        if ($candidate === null || $candidate->class_scope || $candidate->outside_year) {
            throw ValidationException::withMessages(['matricula' => 'O vínculo deixou de ser válido. Confira a escola, o ano e a turma.']);
        }
        if ($candidate->regular_overlap) {
            throw ValidationException::withMessages(['matricula' => 'O aluno já possui escolarização regular sobreposta neste ano letivo. Confira a matrícula existente.']);
        }

        // O diagnóstico não presume uma data ausente. Na escrita, se não há
        // prova de que as janelas são disjuntas, exigir conferência sem preencher
        // o legado. Um ingresso sem data de pessoa sem outros vínculos continua válido.
        $uncertain = StudentEnrollment::query()->where('student_id', $attributes['student_id'])
            ->where('school_year_id', $attributes['school_year_id'])->whereIn('status', EnrollmentEligibility::STATES)
            ->when($start !== null, fn ($query) => $query
                ->where(fn ($window) => $window->whereNull('ended_at')->orWhere('ended_at', '>=', $start))
                ->where(fn ($window) => $window->whereNull('started_at')->orWhere(fn ($end) => $end->where('status', '!=', 'active')->whereNull('ended_at'))))
            ->exists();
        if ($uncertain) {
            throw ValidationException::withMessages(['matricula' => 'Há matrícula neste ano com janela incompleta. Confira as datas antes de realizar outro ingresso.']);
        }

        return StudentEnrollment::query()->create($attributes);
    }

    private function requireTransaction(): void
    {
        if (DB::connection('tenant')->transactionLevel() < 1) {
            throw new LogicException('O ingresso exige transação municipal.');
        }
    }
}
