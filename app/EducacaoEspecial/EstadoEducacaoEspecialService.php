<?php

namespace App\EducacaoEspecial;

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

/** Estado administrativo da informação, nunca diagnóstico ou prova de atendimento. */
final class EstadoEducacaoEspecialService
{
    public const TABLE = 'student_special_education_state_versions';

    public const AUDIT_TYPE = 'student_special_education_state_version';

    // Mesma matriz da 000084. Não deriva classificação de dados legados.
    private const PROVENANCE = [
        1 => [1],
        2 => [1, 2, 3, 4],
        3 => [2, 3],
        4 => [2, 3],
        5 => [4],
        6 => [4],
        7 => [2],
    ];

    public function registrar(Request $request, string $enrollmentId, int $dominio, int $estado, int $fonte, string $inicio): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->date($inicio);
        if ($dominio < 1 || $dominio > 6) {
            $this->reject('dominio_invalido');
        }
        if (! isset(self::PROVENANCE[$estado])) {
            $this->reject('estado_invalido');
        }
        if ($fonte < 1 || $fonte > 4) {
            $this->reject('fonte_invalida');
        }
        if (! in_array($fonte, self::PROVENANCE[$estado], true)) {
            $this->reject('proveniencia_incompativel');
        }

        $db = DB::connection('tenant');

        try {
            return $db->transaction(function () use ($db, $request, $enrollmentId, $dominio, $estado, $fonte, $inicio): string {
                [$entry, $year, $student] = $this->lockEnrollment($db, $request, $enrollmentId);
                $rows = $db->table(self::TABLE)->where('enrollment_id', $entry->id)
                    ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                    ->where('domain_code', $dominio)->orderBy('id')->lockForUpdate()
                    ->get(['id', 'state_code', 'source_code', 'valid_from', 'valid_until']);
                $this->authorize($request, $entry->school_id);
                if ($entry->status !== 'active' || $entry->deleted_at !== null || $entry->ended_at !== null
                    || $student->deleted_at !== null
                    || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
                    $this->reject('vinculo_inativo_ou_encerrado');
                }
                if ($year->deleted_at !== null || $year->status === 'completed') {
                    $this->reject('ano_letivo_indisponivel');
                }
                if ($inicio < today()->toDateString()) {
                    $this->reject('inicio_retroativo_nao_permitido');
                }
                if ($entry->started_at === null || $year->start_date === null || $year->end_date === null
                    || $inicio < $entry->started_at || $inicio < $year->start_date || $inicio > $year->end_date) {
                    $this->reject('inicio_fora_da_vigencia');
                }
                foreach ($rows as $row) {
                    if ($row->valid_until === null) {
                        if ($row->valid_from === $inicio && (int) $row->state_code === $estado && (int) $row->source_code === $fonte) {
                            return $row->id;
                        }
                        $this->reject('versao_aberta_exige_encerramento');
                    }
                    if ($row->valid_until > $inicio && $row->valid_until > $row->valid_from) {
                        $this->reject('conflito_vigencia_estado');
                    }
                }

                $id = (string) Str::uuid();
                $metadata = [
                    'id' => $id, 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
                    'school_year_id' => $entry->school_year_id, 'domain_code' => $dominio,
                    'valid_from' => $inicio, 'valid_until' => null,
                ];
                $actor = $this->authorize($request, $entry->school_id);
                $db->table(self::TABLE)->insert([
                    ...$metadata, 'state_code' => $estado, 'source_code' => $fonte, 'recorded_by' => $actor->id,
                ]);
                $this->audit('registered', $metadata, $actor);

                return $id;
            }, 3);
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23505', '23P01'], true)
                && (str_contains($exception->getMessage(), 'special_education_state_one_open')
                    || str_contains($exception->getMessage(), 'special_education_state_no_overlap'))) {
                $this->reject('conflito_vigencia_estado');
            }
            throw $exception;
        }
    }

    public function encerrar(Request $request, string $versionId, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($versionId);
        $this->date($fim);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $versionId, $fim): string {
            // Pré-leitura apenas do identificador de vínculo; a versão
            // só é travada após os pais, sem carregar estado ou fonte.
            $initial = $db->table(self::TABLE)->where('id', $versionId)->first(['enrollment_id']);
            abort_if($initial === null, 404);
            [$entry, $year] = $this->lockEnrollment($db, $request, $initial->enrollment_id);
            $row = $db->table(self::TABLE)->where('id', $versionId)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                ->lockForUpdate()->first(['id', 'domain_code', 'valid_from', 'valid_until']);
            abort_if($row === null, 404);
            $actor = $this->authorize($request, $entry->school_id);
            if ($row->valid_until !== null) {
                if ($row->valid_until === $fim) {
                    return $row->id;
                }
                $this->reject('versao_ja_encerrada');
            }

            // Regularização na escola de origem inclusive após transferência;
            // fim exclusivo, intervalo vazio permitido para cancelamento.
            if ($year->end_date === null) {
                $this->reject('fim_fora_da_vigencia');
            }
            $limit = CarbonImmutable::parse($year->end_date)->addDay()->toDateString();
            if ($entry->ended_at !== null) {
                $limit = min($limit, max($row->valid_from, $entry->ended_at));
            }
            if ($fim < $row->valid_from || $fim > $limit) {
                $this->reject('fim_fora_da_vigencia');
            }
            if ($db->table(self::TABLE)->where('id', $row->id)->whereNull('valid_until')
                ->update(['valid_until' => $fim]) !== 1) {
                throw new LogicException('Encerramento da versão de estado não realizado sob trava.');
            }
            $this->audit('closed', [
                'id' => $row->id, 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
                'school_year_id' => $entry->school_year_id, 'domain_code' => (int) $row->domain_code,
                'valid_from' => $row->valid_from, 'valid_until' => $fim,
            ], $actor);

            return $row->id;
        }, 3);
    }

    private function lockEnrollment(Connection $db, Request $request, string $id): array
    {
        $initial = $db->table('student_enrollments')->where('id', $id)
            ->first(['id', 'student_id', 'school_id', 'school_year_id']);
        abort_if($initial === null, 404);
        $this->authorize($request, $initial->school_id);
        // Pais antes do vínculo, na mesma ordem da movimentação escolar.
        // Não trava turma: nenhuma operação depende dela.
        $year = $db->table('school_years')->where('id', $initial->school_year_id)->sharedLock()
            ->first(['id', 'start_date', 'end_date', 'status', 'deleted_at']);
        $student = $db->table('students')->where('id', $initial->student_id)->lockForUpdate()->first(['id', 'deleted_at']);
        $entry = $db->table('student_enrollments')->where('id', $id)->lockForUpdate()
            ->first(['id', 'student_id', 'school_id', 'school_year_id', 'status', 'started_at', 'ended_at', 'deleted_at']);
        abort_if($year === null || $student === null || $entry === null, 404);
        if ($entry->student_id !== $initial->student_id || $entry->school_id !== $initial->school_id
            || $entry->school_year_id !== $initial->school_year_id) {
            $this->reject('escopo_alterado_refaca_consulta');
        }

        return [$entry, $year, $student];
    }

    private function authenticate(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);

        return [$municipality, $user];
    }

    private function authorize(Request $request, string $schoolId): User
    {
        [$municipality, $user] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        Gate::forUser($user)->authorize('manageHealth', [$school, $municipality]);

        return $user;
    }

    private function audit(string $action, array $metadata, User $actor): void
    {
        // Nunca registrar estado, fonte, student_id ou conteúdo clínico.
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE,
            $metadata['id'], null, $metadata, userId: $actor->id);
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
        throw ValidationException::withMessages(['estado_educacao_especial' => $reason]);
    }
}
