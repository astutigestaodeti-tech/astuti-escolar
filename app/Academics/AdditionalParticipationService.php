<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Gravação humana da participação adicional; não comprova frequência ou receita. */
final class AdditionalParticipationService
{
    public const TABLE = 'enrollment_additional_participations';

    public const AUDIT_TYPE = 'enrollment_additional_participation';

    public function registrar(Request $request, string $enrollmentId, string $classId, string $start): string
    {
        $this->authenticate($request);
        $this->date($start);
        $this->uuid($enrollmentId);
        $this->uuid($classId);
        $db = DB::connection('tenant');

        try {
            return $db->transaction(function () use ($db, $request, $enrollmentId, $classId, $start): string {
                [$entry, $class, $year, $student, $siblings] = $this->lockScope($db, $request, $enrollmentId, $classId, $start);
                if ($entry->status !== 'active' || $entry->ended_at !== null || $entry->deleted_at !== null
                    || $student->deleted_at !== null || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
                    $this->reject('vinculo_curricular_encerrado_ou_transferido');
                }
                if ($year->deleted_at !== null || $year->status === 'completed'
                    || $class->deleted_at !== null || $class->status !== 'active') {
                    $this->reject('ano_ou_turma_indisponivel');
                }
                if ($entry->started_at === null || $start < $entry->started_at
                    || $start < $year->start_date || $start > $year->end_date) {
                    $this->reject('inicio_fora_da_vigencia');
                }

                $allocation = EnrollmentAllocationHistory::atDate($start)
                    ->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
                    ->where('school_year_id', $entry->school_year_id)->lockForUpdate()->first();
                if ($allocation === null || $allocation->school_class_id === null
                    || ! in_array((int) $allocation->class_type, [6, 9], true)) {
                    $this->reject('alocacao_curricular_nao_comprovada');
                }
                // O tipo atual não é história: somente um corte na data da
                // última alteração censitária ou posterior pode usá-lo.
                $census = $db->table('school_class_census')->where('school_class_id', $classId)
                    ->lockForUpdate()->first(['class_type', 'updated_at']);
                if ($census === null || $census->updated_at === null || $census->class_type === null
                    || $start < CarbonImmutable::parse($census->updated_at, config('app.timezone'))
                        ->setTimezone(config('app.timezone'))->toDateString()) {
                    $this->reject('tipo_da_turma_nao_comprovado_na_data');
                }
                $type = (int) $census->class_type;
                if (! in_array($type, [4, 5], true)) {
                    $this->reject('tipo_da_turma_ofertante_invalido');
                }
                $this->assertNoLegacy($db, $siblings, $classId, $start, $year->end_date);

                $rows = $db->table(self::TABLE)->where('enrollment_id', $entry->id)
                    ->where('school_class_id', $classId)->orderBy('id')->lockForUpdate()->get();
                $actor = $this->authorize($request, $entry->school_id, $class->school_id, true);
                foreach ($rows as $row) {
                    if ($row->valid_until === null && $row->valid_from === $start && (int) $row->class_type === $type) {
                        return $row->id;
                    }
                    if ($row->valid_until === null || ($row->valid_until > $start && $row->valid_until > $row->valid_from)) {
                        $this->reject('conflito_participacao_adicional');
                    }
                }

                $data = [
                    'id' => (string) Str::uuid(),
                    'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
                    'offering_school_id' => $class->school_id, 'school_year_id' => $entry->school_year_id,
                    'school_class_id' => $classId, 'class_type' => $type,
                    'valid_from' => $start, 'valid_until' => null,
                ];
                $db->table(self::TABLE)->insert([...$data, 'recorded_by' => $actor->id, 'recorded_at' => now()]);
                $this->audit('registered', $data, $actor, 'registro');

                return $data['id'];
            }, 3);
        } catch (QueryException $exception) {
            // Não converter falha de auditoria ou outro problema SQL em
            // sucesso idempotente. Apenas as constraints desta operação.
            if (in_array($exception->getCode(), ['23505', '23P01'], true)
                && (str_contains($exception->getMessage(), 'additional_participation_one_open')
                    || str_contains($exception->getMessage(), 'additional_participation_no_overlap'))) {
                $this->reject('conflito_participacao_adicional');
            }
            throw $exception;
        }
    }

    public function encerrar(Request $request, string $participationId, string $end): string
    {
        $this->authenticate($request);
        $this->uuid($participationId);
        $this->date($end);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $participationId, $end): string {
            $initial = $db->table(self::TABLE)->where('id', $participationId)->first();
            abort_if($initial === null, 404);
            [$entry, $class, $year] = $this->lockScope($db, $request, $initial->enrollment_id, $initial->school_class_id, null);
            $row = $db->table(self::TABLE)->where('id', $participationId)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $actor = $this->authorize($request, $entry->school_id, $class->school_id, false);
            if ($row->valid_until !== null) {
                if ($row->valid_until === $end) {
                    return $row->id;
                }
                $this->reject('participacao_ja_encerrada');
            }
            // Fim exclusivo: inclui o último dia do ano quando encerra no
            // dia seguinte. Encerramento vazio cancela uma vigência futura.
            $limit = CarbonImmutable::parse($year->end_date)->addDay()->toDateString();
            if ($entry->ended_at !== null) {
                $limit = min($limit, max($row->valid_from, $entry->ended_at));
            }
            if ($end < $row->valid_from || $end > $limit) {
                $this->reject('fim_fora_da_vigencia');
            }
            if ($db->table(self::TABLE)->where('id', $row->id)->whereNull('valid_until')
                ->update(['valid_until' => $end]) !== 1) {
                throw new LogicException('Encerramento da participação não realizado sob trava.');
            }
            $this->audit('closed', [
                'id' => $row->id, 'enrollment_id' => $row->enrollment_id, 'school_id' => $row->school_id,
                'offering_school_id' => $row->offering_school_id, 'school_year_id' => $row->school_year_id,
                'school_class_id' => $row->school_class_id, 'class_type' => (int) $row->class_type,
                'valid_from' => $row->valid_from, 'valid_until' => $end,
            ], $actor, 'encerramento');

            return $row->id;
        }, 3);
    }

    /** Turmas antes do ano e dos pais; mesma ordem da movimentação escolar. */
    private function lockScope(Connection $db, Request $request, string $enrollmentId, string $classId, ?string $start): array
    {
        $entry = $db->table('student_enrollments')->where('id', $enrollmentId)
            ->first(['id', 'student_id', 'school_id', 'school_year_id', 'school_class_id']);
        $class = $db->table('school_classes')->where('id', $classId)->first(['id', 'school_id', 'school_year_id']);
        abort_if($entry === null || $class === null, 404);
        $this->authorize($request, $entry->school_id, $class->school_id, $start !== null);
        if ($entry->school_year_id !== $class->school_year_id) {
            $this->reject('ano_da_turma_divergente');
        }
        $historicalClass = $start === null ? null : EnrollmentAllocationHistory::atDate($start)
            ->where('enrollment_id', $entry->id)->value('school_class_id');
        $classIds = array_values(array_unique(array_filter([$classId, $entry->school_class_id, $historicalClass])));
        $classes = $db->table('school_classes')->whereIn('id', $classIds)->orderBy('id')->lockForUpdate()
            ->get(['id', 'school_id', 'school_year_id', 'status', 'deleted_at'])->keyBy('id');
        $lockedClass = $classes->get($classId);
        abort_if($lockedClass === null, 404);
        $year = $db->table('school_years')->where('id', $entry->school_year_id)->sharedLock()
            ->first(['id', 'start_date', 'end_date', 'status', 'deleted_at']);
        abort_if($year === null, 404);
        $schoolIds = array_unique([$entry->school_id, $class->school_id]);
        $db->table('schools')->whereIn('id', $schoolIds)->orderBy('id')->lockForUpdate()->get(['id']);
        $student = $db->table('students')->where('id', $entry->student_id)->lockForUpdate()->first(['id', 'deleted_at']);
        abort_if($student === null, 404);

        // Serializa todos os vínculos da pessoa no exercício, inclusive os
        // legados de outra escola; nunca entrega seus dados ao chamador.
        $entries = $db->table('student_enrollments')->where('student_id', $entry->student_id)
            ->where('school_year_id', $entry->school_year_id)->orderBy('id')->lockForUpdate()
            ->get(['id', 'student_id', 'school_id', 'school_year_id', 'school_class_id', 'status', 'started_at', 'ended_at', 'deleted_at'])->keyBy('id');
        $locked = $entries->get($enrollmentId);
        if ($locked === null || $locked->school_id !== $entry->school_id || $locked->school_class_id !== $entry->school_class_id
            || $lockedClass->school_id !== $class->school_id || $lockedClass->school_year_id !== $year->id
            || ($start !== null && EnrollmentAllocationHistory::atDate($start)->where('enrollment_id', $entry->id)
                ->value('school_class_id') !== $historicalClass)) {
            $this->reject('escopo_alterado_refaca_consulta');
        }
        $siblings = $entries->except([$enrollmentId])->values();

        return [$locked, $lockedClass, $year, $student, $siblings];
    }

    private function assertNoLegacy(Connection $db, iterable $siblings, string $classId, string $start, string $yearEnd): void
    {
        $ids = [];
        foreach ($siblings as $sibling) {
            $ids[] = $sibling->id;
            // Vínculo atual na mesma turma sem prova de janela disjunta:
            // inclusive cadastro incompleto ou excluído de forma lógica.
            if ($sibling->school_class_id === $classId
                && ($sibling->started_at === null || $sibling->started_at <= $yearEnd)
                && ($sibling->ended_at === null || $sibling->ended_at > $start)) {
                $this->reject('conflito_matricula_legada');
            }
        }
        // Histórico na turma ofertante: tipo divergente/desconhecido também
        // é conflito a reconciliar, não evidência para duplicar a participação.
        if ($ids !== [] && $db->table(EnrollmentAllocationHistory::TABLE)->whereIn('enrollment_id', $ids)
            ->where('school_class_id', $classId)->where('valid_from', '<=', $yearEnd)
            ->where(fn ($q) => $q->whereNull('valid_until')
                ->orWhere(fn ($q) => $q->where('valid_until', '>', $start)->whereColumn('valid_until', '>', 'valid_from')))
            ->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
            $this->reject('conflito_matricula_legada');
        }
    }

    private function authenticate(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);

        return [$municipality, $user];
    }

    private function authorize(Request $request, string $origin, string $offering, bool $activeSchools): User
    {
        [$municipality, $user] = $this->authenticate($request);
        $gate = Gate::forUser($user);
        foreach (array_unique([$origin, $offering]) as $id) {
            $school = School::query()->withTrashed()->findOrFail($id, ['id', 'status', 'deleted_at']);
            $gate->authorize('manageStudents', [$school, $municipality]);
            if ($activeSchools && ($school->status !== 'active' || $school->trashed())) {
                $this->reject('escola_indisponivel');
            }
        }

        return $user;
    }

    private function audit(string $action, array $data, User $actor, string $reason): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE,
            $data['id'], null, [...$data, 'reason_code' => $reason], userId: $actor->id);
    }

    private function date(string $value): void
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->reject('data_invalida');
        }
    }

    private function uuid(string $id): void
    {
        abort_unless(Str::isUuid($id), 404);
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['participacao' => $reason]);
    }
}
