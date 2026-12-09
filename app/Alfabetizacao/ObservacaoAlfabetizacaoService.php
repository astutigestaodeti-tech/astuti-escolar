<?php

namespace App\Alfabetizacao;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\GradeAccess;
use App\Academics\PedagogicalAccess;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sondagem individual com data comprovada, sem alterar a sondagem legada. */
final class ObservacaoAlfabetizacaoService
{
    public const TABLE = 'literacy_observation_versions';

    public const AUDIT_TYPE = 'literacy_observation_version';

    public function registrar(Request $request, string $enrollmentId, string $periodId, string $rubricVersionId, string $observadoEm, int $nivelEscrita, int $nivelLeitura): string
    {
        [$municipality, $actor] = $this->authenticate($request);
        $this->uuid($enrollmentId, $periodId, $rubricVersionId);
        $this->date($observadoEm);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $actor, $enrollmentId, $periodId, $rubricVersionId, $observadoEm, $nivelEscrita, $nivelLeitura): string {
            [$entry, $year, $student] = $this->lockEnrollment($db, $request, $municipality, $actor, $enrollmentId);
            $period = $this->period($db, $entry, $periodId);
            $class = $this->allocation($entry, $observadoEm);
            $this->authorize($request, $municipality, $actor, $entry, $class, $observadoEm, false);
            if (null !== $period->closed_at) {
                $this->reject('bimestre_fechado');
            }
            $this->validateScope($db, $entry, $year, $student, $period, $class, $observadoEm);
            $this->levels($db, $rubricVersionId, $nivelEscrita, $nivelLeitura);
            $rows = $this->versions($db, $entry->id, $period->id);
            $this->authorize($request, $municipality, $actor, $entry, $class, $observadoEm, false);
            $this->validateScope($db, $entry, $year, $student, $period, $class, $observadoEm);

            foreach ($rows as $row) {
                if ($observadoEm !== $row->observed_on || 1 !== (int) $row->revision) {
                    continue;
                }
                if ($class->id === $row->school_class_id && strtolower($rubricVersionId) === $row->rubric_version_id
                    && $this->sameValues($row, $observadoEm, $nivelEscrita, $nivelLeitura)) {
                    return $row->id;
                }
                $this->reject('observacao_divergente_exige_revisao');
            }
            $this->assertFreeDate($rows, $observadoEm);
            $id = (string) Str::uuid();
            $data = [
                'id' => $id, 'observation_id' => $id, 'revision' => 1, 'previous_version_id' => null,
                'enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
                'school_class_id' => $class->id, 'academic_period_id' => $period->id, 'term' => (int) $period->number,
                'rubric_version_id' => strtolower($rubricVersionId), 'observed_on' => $observadoEm,
                'writing_level_code' => $nivelEscrita, 'reading_level_code' => $nivelLeitura, 'revision_reason_code' => null,
            ];
            $db->table(self::TABLE)->insert([...$data, 'recorded_by' => $actor->id]);
            $this->audit('registered', $data, $actor);

            return $id;
        }, 3);
    }

    public function revisar(Request $request, string $versionId, int $motivo, string $dataObservacao, int $escrita, int $leitura): string
    {
        [$municipality, $actor] = $this->authenticate($request);
        $this->uuid($versionId);
        $this->date($dataObservacao);
        if (! in_array($motivo, [1, 2, 3, 4], true)) {
            $this->reject('motivo_revisao_invalido');
        }
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $actor, $versionId, $motivo, $dataObservacao, $escrita, $leitura): string {
            $initial = $db->table(self::TABLE)->where('id', $versionId)->first(['enrollment_id', 'academic_period_id']);
            abort_if(null === $initial, 404);
            [$entry, $year, $student] = $this->lockEnrollment($db, $request, $municipality, $actor, $initial->enrollment_id);
            $period = $this->period($db, $entry, $initial->academic_period_id);
            $rows = $this->versions($db, $entry->id, $period->id);
            $previous = $rows->firstWhere('id', strtolower($versionId));
            abort_if(null === $previous, 404);

            $class = $this->allocation($entry, $dataObservacao);
            $oldClass = $this->allocation($entry, $previous->observed_on);
            $closed = null !== $period->closed_at;
            $this->authorize($request, $municipality, $actor, $entry, $oldClass, $previous->observed_on, $closed);
            $this->authorize($request, $municipality, $actor, $entry, $class, $dataObservacao, $closed);
            // A 000087 fixa o escopo e a rubrica na cadeia, inclusive a turma.
            if ($previous->school_class_id !== $class->id || $previous->school_class_id !== $oldClass->id) {
                $this->reject('revisao_nao_pode_alterar_turma');
            }
            $this->validateScope($db, $entry, $year, $student, $period, $class, $dataObservacao);
            $this->levels($db, $previous->rubric_version_id, $escrita, $leitura);
            $this->authorize($request, $municipality, $actor, $entry, $oldClass, $previous->observed_on, $closed);
            $this->authorize($request, $municipality, $actor, $entry, $class, $dataObservacao, $closed);
            $this->validateScope($db, $entry, $year, $student, $period, $class, $dataObservacao);

            $successor = $rows->firstWhere('previous_version_id', $previous->id);
            if (null !== $successor) {
                if ($motivo === (int) $successor->revision_reason_code && $this->sameValues($successor, $dataObservacao, $escrita, $leitura)) {
                    return $successor->id;
                }
                $this->reject('versao_observacao_desatualizada');
            }
            $this->assertFreeDate($rows, $dataObservacao, $previous->observation_id);
            if ($this->sameValues($previous, $dataObservacao, $escrita, $leitura)) {
                $this->reject('revisao_sem_alteracao');
            }
            if ((int) $previous->revision >= 2147483647) {
                $this->reject('limite_revisoes_observacao');
            }
            $id = (string) Str::uuid();
            $data = [
                'id' => $id, 'observation_id' => $previous->observation_id, 'revision' => (int) $previous->revision + 1,
                'previous_version_id' => $previous->id, 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
                'school_year_id' => $entry->school_year_id, 'school_class_id' => $previous->school_class_id,
                'academic_period_id' => $period->id, 'term' => (int) $period->number, 'rubric_version_id' => $previous->rubric_version_id,
                'observed_on' => $dataObservacao, 'writing_level_code' => $escrita, 'reading_level_code' => $leitura, 'revision_reason_code' => $motivo,
            ];
            $db->table(self::TABLE)->insert([...$data, 'recorded_by' => $actor->id]);
            $this->audit('revised', $data, $actor);

            return $id;
        }, 3);
    }

    private function authenticate(Request $request, ?Municipality $expected = null, ?string $actorId = null): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && 'active' === $municipality->status
            && $municipality->db_key === $context->db_key
            && (null === $expected || ($municipality->id === $expected->id && $municipality->db_key === $expected->db_key))
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && (null === $actorId || $actor->id === $actorId)
            && app(TwoFactorSession::class)->isVerifiedWithoutBypass($request, $actor), 403);
        // Sem herdar a visibilidade municipal nem a permissão opcional da secretaria.
        abort_unless(DB::connection('platform')->table('memberships')->where('municipality_id', $municipality->id)
            ->where('user_id', $actor->id)->where('status', 'active')
            ->whereIn('role', ['teacher', 'school_director', 'school_coordinator'])->exists(), 403);

        return [$municipality, $actor];
    }

    private function lockEnrollment(Connection $db, Request $request, Municipality $municipality, User $actor, string $id): array
    {
        $initial = $db->table('student_enrollments')->where('id', $id)
            ->first(['id', 'student_id', 'school_id', 'school_year_id']);
        abort_if(null === $initial, 404);
        $this->authenticate($request, $municipality, $actor->id);
        abort_unless(DB::connection('platform')->table('memberships as m')
            ->join('school_scopes as s', 's.membership_id', '=', 'm.id')
            ->where('m.municipality_id', $municipality->id)->where('m.user_id', $actor->id)
            ->where('m.status', 'active')->whereIn('m.role', ['teacher', 'school_director', 'school_coordinator'])
            ->where('s.school_id', $initial->school_id)->exists(), 403);
        // Ordem #476/#478: ano compartilhado, pessoa, vínculo, período e
        // leitura das versões em UUID crescente. O vínculo serializa a cadeia;
        // as versões são imutáveis e o papel web só tem SELECT/INSERT.
        $year = $db->table('school_years')->where('id', $initial->school_year_id)->sharedLock()
            ->first(['id', 'status', 'deleted_at', 'start_date', 'end_date']);
        $student = $db->table('students')->where('id', $initial->student_id)->lockForUpdate()->first(['id', 'deleted_at']);
        $entry = $db->table('student_enrollments')->where('id', $id)->lockForUpdate()
            ->first(['id', 'student_id', 'school_id', 'school_year_id', 'started_at', 'ended_at', 'deleted_at']);
        abort_if(null === $year || null === $student || null === $entry, 404);
        if ($entry->student_id !== $initial->student_id || $entry->school_id !== $initial->school_id
            || $entry->school_year_id !== $initial->school_year_id) {
            $this->reject('escopo_alterado_refaca_consulta');
        }

        return [$entry, $year, $student];
    }

    private function period(Connection $db, object $entry, string $id): object
    {
        // O fechamento e a reconfiguração obtêm FOR UPDATE deste período.
        $period = $db->table('academic_periods')->where('id', $id)->where('school_year_id', $entry->school_year_id)
            ->where('kind', 'bimestre')->whereBetween('number', [1, 4])->sharedLock()
            ->first(['id', 'number', 'starts_on', 'ends_on', 'closed_at']);
        abort_if(null === $period, 404);

        return $period;
    }

    private function allocation(object $entry, string $date): SchoolClass
    {
        $allocations = EnrollmentAllocationHistory::atDate($date)->where('enrollment_id', $entry->id)
            ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
            ->get(['school_class_id', 'class_type', 'class_inep_stage_code', 'inep_stage_code']);
        if (1 !== $allocations->count()) {
            $this->reject('alocacao_curricular_nao_comprovada');
        }
        $allocation = $allocations->first();
        $individual = null === $allocation->inep_stage_code ? null : (int) $allocation->inep_stage_code;
        $stage = (int) $allocation->class_inep_stage_code;
        $eligible = match ($stage) {
            14, 15 => null === $individual || $individual === $stage,
            22, 23, 56 => in_array($individual, [14, 15], true),
            default => false,
        };
        if (null === $allocation->school_class_id || ! in_array((int) $allocation->class_type, [6, 9], true) || ! $eligible) {
            $this->reject('alocacao_curricular_nao_comprovada');
        }

        return SchoolClass::query()->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
            ->where('status', 'active')->findOrFail($allocation->school_class_id, ['id', 'school_id', 'school_year_id', 'status']);
    }

    private function authorize(Request $request, Municipality $expected, User $originalActor, object $entry, SchoolClass $class, string $date, bool $closed): void
    {
        [$municipality, $actor] = $this->authenticate($request, $expected, $originalActor->id);
        $school = School::query()->where('status', 'active')->findOrFail($entry->school_id, ['id', 'status']);
        $directs = app(PedagogicalAccess::class)->directs($actor, $municipality, $school);
        if ($closed) {
            abort_unless($directs && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

            return;
        }
        if ($directs) {
            return;
        }
        $grade = app(GradeAccess::class);
        abort_unless($grade->isAssignedTeacher($actor, $municipality, $school, $class, Carbon::parse($date, 'America/Sao_Paulo'))
            && $grade->isAssignedTeacher($actor, $municipality, $school, $class, today('America/Sao_Paulo')), 403);
    }

    private function validateScope(Connection $db, object $entry, object $year, object $student, object $period, SchoolClass $class, string $date): void
    {
        if ($date > today('America/Sao_Paulo')->toDateString()) {
            $this->reject('data_observacao_futura');
        }
        if ('active' !== $year->status || null !== $year->deleted_at || null === $year->start_date || null === $year->end_date
            || null !== $student->deleted_at || null !== $entry->deleted_at || null === $entry->started_at
            || $date < $entry->started_at || (null !== $entry->ended_at && $date >= $entry->ended_at)
            || $date < $year->start_date || $date > $year->end_date || $date < $period->starts_on || $date > $period->ends_on) {
            $this->reject('data_fora_da_vigencia');
        }
        // Não obter lock da turma depois do vínculo. A linha de fechamento
        // é protegida à parte; o trigger da 000087 também valida estes fatos.
        $closure = $db->table('class_year_closures')->where('school_class_id', $class->id)->sharedLock()->first(['closed_at']);
        if (null !== $closure?->closed_at
            || ! $db->table('school_classes')->where('id', $class->id)->where('school_id', $entry->school_id)
                ->where('school_year_id', $entry->school_year_id)->where('status', 'active')->whereNull('deleted_at')->exists()
            || ! $db->table('schools')->where('id', $entry->school_id)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            $this->reject('turma_ou_escola_indisponivel');
        }
    }

    private function levels(Connection $db, string $rubric, int $writing, int $reading): void
    {
        if (! $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $rubric)->where('status', 'published')->exists()) {
            $this->reject('rubrica_nao_publicada');
        }
        // Publicada é imutável; não há necessidade de trava de edição no catálogo.
        foreach ([1 => $writing, 2 => $reading] as $domain => $code) {
            if ($code < 0 || $code > 32767
                || ! $db->table(RubricaAlfabetizacaoService::LEVELS)->where('rubric_version_id', $rubric)
                    ->where('domain_code', $domain)->where('level_code', $code)->exists()) {
                $this->reject('nivel_rubrica_invalido');
            }
        }
    }

    private function versions(Connection $db, string $entry, string $period): Collection
    {
        return $db->table(self::TABLE)->where('enrollment_id', $entry)->where('academic_period_id', $period)
            ->orderBy('id')->get();
    }

    private function assertFreeDate(Collection $rows, string $date, ?string $root = null): void
    {
        // Reserva a data em todas as versões da outra cadeia, inclusive o
        // original: reenvios tardios não podem se tornar uma nova observação.
        if ($rows->contains(fn (object $row): bool => $date === $row->observed_on && $root !== $row->observation_id)) {
            $this->reject('data_observacao_conflitante');
        }
    }

    private function sameValues(object $row, string $date, int $writing, int $reading): bool
    {
        return $date === $row->observed_on && $writing === (int) $row->writing_level_code
            && $reading === (int) $row->reading_level_code;
    }

    private function audit(string $action, array $data, User $actor): void
    {
        // Allowlist adicional no AuditTrail; sem data pessoal, nome, texto
        // de critério, student_id ou informação de saúde.
        unset($data['observed_on']);
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $data['id'], null, $data, userId: $actor->id);
    }

    private function date(string $value): void
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->reject('data_invalida');
        }
    }

    private function uuid(string ...$ids): void
    {
        foreach ($ids as $id) {
            abort_unless(Str::isUuid($id), 404);
        }
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['observacao_alfabetizacao' => $reason]);
    }
}
