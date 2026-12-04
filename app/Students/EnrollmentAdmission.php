<?php

namespace App\Students;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\SchoolYearWriteGuard;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            // O save auditado adquire locks exclusivos dos pais.
            // Antecipar o lock evita upgrade tardio após travar a pessoa.
            $year = app(SchoolYearWriteGuard::class)->lock($yearId, allowPlanned: true, field: 'started_at');
            $school = School::query()->where('status', 'active')->lockForUpdate()->find($schoolId);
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
            ], (int) $year->year);
        }, 3);
    }

    /**
     * O trigger do elo exige destino persistido. Revalidar após o elo real,
     * antes do commit; qualquer falha desfaz origem, destino e auditoria.
     */
    public function transferLocked(StudentEnrollment $source, string $destinationId, string $date): StudentEnrollment
    {
        $this->requireTransaction();
        Student::query()->lockForUpdate()->findOrFail($source->student_id);
        $this->assertNoUncorrectedDeath($source->student_id);
        $attributes = [
            'id' => (string) Str::uuid(), 'student_id' => $source->student_id,
            'school_id' => $destinationId, 'school_year_id' => $source->school_year_id,
            'status' => 'active', 'started_at' => $date,
        ];
        $destination = StudentEnrollment::query()->create($attributes);
        DB::connection('tenant')->table('enrollment_transfer_links')->insert([
            'source_enrollment_id' => $source->id, 'destination_enrollment_id' => $destination->id,
            'transfer_date' => $date,
        ]);
        $this->validateCandidate($attributes, $destination->id, $source->id);
        app(EnrollmentAllocationHistory::class)->record($destination, 'transferencia', 'Ingresso por transferência interna', $date);

        return $destination;
    }

    private function createLocked(array $attributes, ?int $returnYear = null): StudentEnrollment
    {
        $this->assertNoUncorrectedDeath($attributes['student_id']);
        if ($returnYear !== null) {
            $this->assertReturnBoundary($attributes['student_id'], $returnYear, $attributes['started_at']);
        }
        $this->validateCandidate($attributes);

        $entry = StudentEnrollment::query()->create($attributes);
        app(EnrollmentAllocationHistory::class)->record($entry, 'ingresso', 'Registro de matrícula');

        return $entry;
    }

    /** O arquivamento de um registro de óbito não é prova de correção. */
    private function assertNoUncorrectedDeath(string $studentId): void
    {
        if (StudentEnrollment::withTrashed()->where('student_id', $studentId)->where('status', 'deceased')->exists()) {
            throw ValidationException::withMessages(['matricula' => 'Não é possível matricular pelo ingresso comum: existe registro de óbito não corrigido. A direção responsável deve conferir o lançamento.']);
        }
    }

    /** A saída anterior é inclusiva; o retorno não cria um elo de transferência. */
    private function assertReturnBoundary(string $studentId, int $year, string $start): void
    {
        $invalid = StudentEnrollment::query()->where('student_id', $studentId)
            ->whereIn('status', ['left_network', 'abandoned', 'transferred', StudentEnrollment::CORRECTED_DEATH])
            ->whereHas('schoolYear', fn ($query) => $query->where('year', '<=', $year))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $start))
            ->exists();
        if ($invalid) {
            throw ValidationException::withMessages(['matricula' => 'A data de início do retorno deve ser posterior à data de saída anterior. Confira os encerramentos sem data antes de prosseguir.']);
        }
    }

    /** A restauração técnica mantém o UUID e sua janela: não é um ingresso. */
    public function validateRestorationLocked(StudentEnrollment $entry): void
    {
        $this->requireTransaction();
        Student::query()->lockForUpdate()->findOrFail($entry->student_id);
        $this->assertNoUncorrectedDeath($entry->student_id);
        $this->validateCandidate([
            'student_id' => $entry->student_id, 'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id, 'school_class_id' => $entry->school_class_id,
            'started_at' => $entry->started_at?->toDateString(),
        ], $entry->id);
    }

    private function validateCandidate(array $attributes, ?string $existingId = null, ?string $sourceId = null): void
    {
        $start = $attributes['started_at'] ?? null;
        $candidate = $this->eligibility->candidate($attributes['student_id'], $attributes['school_id'], $attributes['school_year_id'],
            $attributes['school_class_id'] ?? null, $start, null, 'active', $existingId);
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
            ->when($existingId !== null, fn ($query) => $query->where('id', '<>', $existingId))
            // Só a origem do elo recém-validado pelo trigger tem fronteira
            // conhecida mesmo se o início legado for nulo.
            ->when($sourceId !== null, fn ($query) => $query->where('id', '<>', $sourceId))
            ->when($start !== null, fn ($query) => $query
                ->where(fn ($window) => $window->whereNull('ended_at')->orWhere('ended_at', '>=', $start))
                ->where(fn ($window) => $window->whereNull('started_at')->orWhere(fn ($end) => $end->where('status', '!=', 'active')->whereNull('ended_at'))))
            ->exists();
        if ($uncertain) {
            throw ValidationException::withMessages(['matricula' => 'Há matrícula neste ano com janela incompleta. Confira as datas antes de realizar outro ingresso.']);
        }
    }

    private function requireTransaction(): void
    {
        if (DB::connection('tenant')->transactionLevel() < 1) {
            throw new LogicException('O ingresso exige transação municipal.');
        }
    }
}
