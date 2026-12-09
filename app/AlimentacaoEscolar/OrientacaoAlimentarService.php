<?php

namespace App\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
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

/** Registro administrativo e confirmação técnica, sem prescrição automática. */
final class OrientacaoAlimentarService
{
    public const CATALOG = 'meal_orientation_catalog';

    public const ORIENTATIONS = 'student_meal_orientations';

    public const ITEMS = 'student_meal_orientation_items';

    public const AUDIT_TYPE = 'student_meal_orientation';

    public function registrar(Request $request, string $enrollmentId, string $inicio, array $itens): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->date($inicio);
        $db = DB::connection('tenant');

        try {
            return $db->transaction(function () use ($db, $request, $enrollmentId, $inicio, $itens): string {
                [$entry, $year, $student] = $this->lockEnrollment($db, $request, $enrollmentId);
                if ($entry->status !== 'active' || $entry->deleted_at !== null || $entry->ended_at !== null
                    || $student->deleted_at !== null
                    || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
                    $this->reject('vinculo_inativo_ou_encerrado');
                }
                if ($year->deleted_at !== null || $year->status === 'completed') {
                    $this->reject('ano_letivo_indisponivel');
                }
                if ($entry->started_at === null || $year->start_date === null || $year->end_date === null
                    || $inicio < $entry->started_at || $inicio < $year->start_date || $inicio > $year->end_date) {
                    $this->reject('inicio_fora_da_vigencia');
                }

                $rows = $db->table(self::ORIENTATIONS)->where('enrollment_id', $entry->id)
                    ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'status', 'valid_from', 'valid_until']);
                $normalizados = $this->catalogItems($db, $itens);
                $actor = $this->authorize($request, $entry->school_id);
                foreach ($rows as $row) {
                    if ($row->valid_until === null) {
                        $existing = $db->table(self::ITEMS)->where('orientation_id', $row->id)
                            ->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
                            ->where('school_year_id', $entry->school_year_id)->orderBy('code')
                            ->get(['catalog_version', 'code'])->map(fn (object $item): array => [
                                'catalog_version' => (int) $item->catalog_version, 'code' => (int) $item->code,
                            ])->all();
                        if ($row->status === 'pending' && $row->valid_from === $inicio && $existing === $normalizados) {
                            return $row->id;
                        }
                        // Não encerrar automaticamente orientação já existente,
                        // em especial uma orientação confirmada pela RT no futuro.
                        $this->reject('orientacao_aberta_exige_encerramento');
                    }
                    if ($row->valid_until > $inicio && $row->valid_until > $row->valid_from) {
                        $this->reject('conflito_vigencia_orientacao');
                    }
                }
                $id = (string) Str::uuid();
                $scope = ['enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id];
                $db->table(self::ORIENTATIONS)->insert([
                    'id' => $id, ...$scope, 'status' => 'pending', 'valid_from' => $inicio,
                    'recorded_by' => $actor->id, 'reason_code' => $rows->isEmpty() ? 1 : 2,
                ]);
                $db->table(self::ITEMS)->insert(array_map(fn (array $item): array => [
                    'orientation_id' => $id, ...$scope, ...$item,
                ], $normalizados));
                $this->audit('registered', $id, $scope, 'pending', $inicio, null, count($normalizados), $actor);

                return $id;
            }, 3);
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23505', '23P01'], true)
                && (str_contains($exception->getMessage(), 'meal_orientation_one_open')
                    || str_contains($exception->getMessage(), 'meal_orientation_no_overlap'))) {
                $this->reject('conflito_vigencia_orientacao');
            }
            if ($exception->getCode() === '23503' && str_contains($exception->getMessage(), 'meal_orientation_item_catalog')) {
                $this->reject('catalogo_indisponivel_ou_codigo_invalido');
            }
            throw $exception;
        }
    }

    public function confirmar(Request $request, string $orientationId, int $base, string $dataDocumento): string
    {
        [$municipality, $actor] = $this->authorizeConfirmation($request);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $actor, $orientationId, $base, $dataDocumento): string {
            // Mesma chave do N02b, antes dos locks escolares. A primeira
            // leitura de autoridade não revela a existência da orientação.
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            [$current, $actor] = $this->authorizeConfirmation($request, $municipality, $actor->id);
            $today = today('America/Sao_Paulo')->toDateString();
            $this->assertTechnicalAuthority($db, $current, $actor, $today);
            $this->uuid($orientationId);
            if (! in_array($base, [1, 2, 3], true)) {
                $this->reject('base_confirmacao_invalida');
            }
            $this->date($dataDocumento);

            $initial = $db->table(self::ORIENTATIONS)->where('id', $orientationId)->first(['enrollment_id']);
            abort_if($initial === null, 404);
            [$entry, $year, $student] = $this->lockEnrollment($db, $request, $initial->enrollment_id, technical: true);
            // Ordem #476: ano, pessoa, vínculo; só depois as atribuições
            // relevantes, ordenadas por UUID, e a orientação. Sem lock de turma.
            $db->table(AtribuicaoNutricionistaService::TABLE)
                ->where(fn ($query) => $query->where('assignment_type', 1)->orWhere('user_id', $actor->id))
                ->orderBy('id')->sharedLock()->get(['id']);
            $row = $db->table(self::ORIENTATIONS)->where('id', $orientationId)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                ->lockForUpdate()->first([
                    'id', 'status', 'valid_from', 'valid_until', 'confirmed_by', 'confirmation_basis', 'confirmation_document_date',
                ]);
            abort_if($row === null, 404);
            [$current, $actor] = $this->authorizeConfirmation($request, $municipality, $actor->id);
            $today = today('America/Sao_Paulo')->toDateString();
            $this->assertTechnicalAuthority($db, $current, $actor, $today, $entry);
            abort_unless($db->table('schools')->where('id', $entry->school_id)->where('status', 'active')->whereNull('deleted_at')->exists(), 404);
            if ($entry->status !== 'active' || $entry->deleted_at !== null || $entry->ended_at !== null
                || $student->deleted_at !== null
                || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
                $this->reject('vinculo_inativo_ou_encerrado');
            }
            if ($year->deleted_at !== null || $year->status !== 'active' || $year->start_date === null
                || $year->end_date === null || $today < $year->start_date || $today > $year->end_date) {
                $this->reject('ano_letivo_indisponivel');
            }
            if ($entry->started_at === null || $entry->started_at > $today || $row->valid_from < $entry->started_at
                || $row->valid_from < $year->start_date || $row->valid_from > $year->end_date) {
                $this->reject('inicio_fora_da_vigencia');
            }
            if ($dataDocumento > $today) {
                $this->reject('data_documento_futura');
            }
            if ($dataDocumento < $year->start_date) {
                $this->reject('data_documento_anterior_ao_ano_letivo');
            }
            if ($row->status === 'closed' || $row->valid_until !== null) {
                $this->reject('orientacao_ja_encerrada');
            }
            $count = $db->table(self::ITEMS)->where('orientation_id', $row->id)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->count();
            if ($count === 0) {
                $this->reject('orientacao_sem_itens');
            }
            if ($row->status === 'confirmed') {
                if ($row->confirmed_by === $actor->id && (int) $row->confirmation_basis === $base
                    && $row->confirmation_document_date === $dataDocumento) {
                    return $row->id;
                }
                $this->reject('orientacao_ja_confirmada');
            }

            [$current, $actor] = $this->authorizeConfirmation($request, $municipality, $actor->id);
            // Revalidação imediatamente anterior à escrita, inclusive se o
            // dia mudou enquanto aguardava. A plataforma é outro banco.
            $writeDay = today('America/Sao_Paulo')->toDateString();
            if ($writeDay !== $today) {
                $this->reject('escopo_alterado_refaca_consulta');
            }
            $this->assertTechnicalAuthority($db, $current, $actor, $writeDay, $entry);
            abort_unless($db->table('schools')->where('id', $entry->school_id)->where('status', 'active')->whereNull('deleted_at')->exists(), 404);
            if ($db->table(self::ORIENTATIONS)->where('id', $row->id)->where('status', 'pending')->whereNull('valid_until')->update([
                'status' => 'confirmed', 'confirmed_by' => $actor->id, 'confirmed_at' => $db->raw('clock_timestamp()'),
                'confirmation_basis' => $base, 'confirmation_document_date' => $dataDocumento,
            ]) !== 1) {
                throw new LogicException('Confirmação da orientação não realizada sob trava.');
            }
            app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.confirmed', self::AUDIT_TYPE, $row->id, null, [
                'id' => $row->id, 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
                'school_year_id' => $entry->school_year_id, 'status' => 'confirmed',
                'confirmation_basis' => $base, 'confirmation_document_date' => $dataDocumento, 'item_count' => $count,
            ], userId: $actor->id);

            return $row->id;
        }, 3);
    }

    private function authorizeConfirmation(Request $request, ?Municipality $expected = null, ?string $actorId = null): array
    {
        [$municipality, $actor] = $this->authenticate($request);
        $context = app(TenantContext::class)->current();
        abort_unless($municipality->db_key === $context?->db_key
            && ($expected === null || ($municipality->id === $expected->id && $municipality->db_key === $expected->db_key))
            && ($actorId === null || $actor->id === $actorId), 403);
        if (! Gate::forUser($actor)->allows('confirmPnaeMealOrientation', [School::class, $municipality])) {
            $this->reject('confirmacao_sem_autoridade_tecnica_configurada');
        }

        return [$municipality, $actor];
    }

    private function assertTechnicalAuthority(Connection $db, Municipality $municipality, User $actor, string $today, ?object $entry = null): void
    {
        $assignments = $db->table(AtribuicaoNutricionistaService::TABLE)
            ->where(fn ($query) => $query->where('assignment_type', 1)->orWhere('user_id', $actor->id))
            ->where('valid_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $today))
            ->where('credential_valid_until', '>=', $today)
            ->orderBy('id')->get(['id', 'user_id', 'assignment_type', 'direct_individual_employment']);
        $rt = $assignments->filter(fn (object $row): bool => (int) $row->assignment_type === 1 && (bool) $row->direct_individual_employment);
        // A RT também precisa de usuário e papel ativos, não só uma linha
        // histórica no tenant. Não carregar números de documentos.
        if ($rt->count() !== 1 || ! $this->activeProfessional($municipality, $rt->first()->user_id)
            || ! $this->activeProfessional($municipality, $actor->id)) {
            $this->reject('confirmacao_sem_autoridade_tecnica_configurada');
        }
        foreach ($assignments->where('user_id', $actor->id) as $assignment) {
            $type = (int) $assignment->assignment_type;
            if ($type === 1 && $assignment->id === $rt->first()->id) {
                return;
            }
            if (! in_array($type, [2, 3], true)) {
                continue;
            }
            if ($entry === null) {
                return;
            }
            $schools = $db->table(AtribuicaoNutricionistaService::SCHOOLS)->where('assignment_id', $assignment->id);
            if ((clone $schools)->exists() && ! $schools->where('school_id', $entry->school_id)->exists()) {
                continue;
            }
            if ($type === 2 || $this->infantStage($db, $entry, $today)) {
                return;
            }
        }
        $this->reject('confirmacao_sem_autoridade_tecnica_configurada');
    }

    private function activeProfessional(Municipality $municipality, string $userId): bool
    {
        return DB::connection('platform')->table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.municipality_id', $municipality->id)->where('m.user_id', $userId)
            ->where('m.role', Membership::PNAE_NUTRITIONIST)->where('m.status', 'active')->where('u.status', 'active')->exists();
    }

    private function infantStage(Connection $db, object $entry, string $today): bool
    {
        // Leitura após FOR UPDATE do vínculo. Trocas de turma/etapa e
        // censusChanged gravam o histórico com esse mesmo vínculo travado.
        // Não volta à turma para adquirir lock, evitando inversão.
        $allocation = EnrollmentAllocationHistory::atDate($today)
            ->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
            ->where('school_year_id', $entry->school_year_id)
            ->first(['school_class_id', 'inep_stage_code', 'class_inep_stage_code', 'class_type']);
        if ($allocation === null || $allocation->school_class_id === null
            || ! in_array((int) $allocation->class_type, [6, 9], true)
            || ! $db->table('school_classes')->where('id', $allocation->school_class_id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                ->where('status', 'active')->whereNull('deleted_at')->exists()) {
            return false;
        }
        $individual = $allocation->inep_stage_code === null ? null : (int) $allocation->inep_stage_code;

        return match ((int) $allocation->class_inep_stage_code) {
            1 => $individual === null || $individual === 1,
            2 => $individual === null || $individual === 2,
            3, 56 => in_array($individual, [1, 2], true),
            default => false,
        };
    }

    public function encerrar(Request $request, string $orientationId, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($orientationId);
        $this->date($fim);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $orientationId, $fim): string {
            $initial = $db->table(self::ORIENTATIONS)->where('id', $orientationId)
                ->first(['enrollment_id']);
            abort_if($initial === null, 404);
            [$entry, $year] = $this->lockEnrollment($db, $request, $initial->enrollment_id);
            $row = $db->table(self::ORIENTATIONS)->where('id', $orientationId)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                ->lockForUpdate()->first(['id', 'status', 'valid_from', 'valid_until']);
            abort_if($row === null, 404);
            $count = $db->table(self::ITEMS)->where('orientation_id', $row->id)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->count();
            $actor = $this->authorize($request, $entry->school_id);
            if ($row->status === 'closed') {
                if ($row->valid_until === $fim) {
                    return $row->id;
                }
                $this->reject('orientacao_ja_encerrada');
            }

            // Encerramento administrativo, inclusive após transferência.
            // Fim exclusivo; cancelamento vazio no início, quando necessário.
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
            if ($db->table(self::ORIENTATIONS)->where('id', $row->id)->whereNull('valid_until')
                ->update(['status' => 'closed', 'valid_until' => $fim]) !== 1) {
                throw new LogicException('Encerramento da orientação não realizado sob trava.');
            }
            $this->audit('closed', $row->id, [
                'enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
            ], 'closed', $row->valid_from, $fim, $count, $actor);

            return $row->id;
        }, 3);
    }

    private function lockEnrollment(Connection $db, Request $request, string $id, bool $technical = false): array
    {
        $initial = $db->table('student_enrollments')->where('id', $id)
            ->first(['id', 'student_id', 'school_id', 'school_year_id']);
        abort_if($initial === null, 404);
        if (! $technical) {
            $this->authorize($request, $initial->school_id);
        }
        // Pais antes do vínculo, na mesma ordem da movimentação escolar.
        // Não trava turma; a confirmação lê a alocação depois do vínculo.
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

    /** @return list<array{catalog_version: int, code: int}> */
    private function catalogItems(Connection $db, array $itens): array
    {
        if (! array_is_list($itens) || $itens === [] || count($itens) > 1000) {
            $this->reject('itens_catalogo_obrigatorios_ou_invalidos');
        }
        $porCodigo = [];
        $porVersao = [];
        foreach ($itens as $item) {
            if (! is_array($item) || count($item) !== 2
                || ! is_int($item['catalog_version'] ?? null) || ! is_int($item['code'] ?? null)
                || $item['catalog_version'] < 1 || $item['catalog_version'] > 2147483647
                || $item['code'] < 1 || $item['code'] > 2147483647) {
                $this->reject('itens_catalogo_obrigatorios_ou_invalidos');
            }
            if (isset($porCodigo[$item['code']])) {
                $this->reject('codigo_catalogo_duplicado');
            }
            $porCodigo[$item['code']] = ['catalog_version' => $item['catalog_version'], 'code' => $item['code']];
            $porVersao[$item['catalog_version']][] = $item['code'];
        }
        // Versões publicadas são imutáveis, inclusive após nova publicação.
        $found = $db->table(self::CATALOG.' as item')
            ->join(CatalogoOrientacaoAlimentarService::VERSIONS.' as version', 'version.catalog_version', '=', 'item.catalog_version')
            ->where('version.status', 'published')->where(function ($query) use ($porVersao): void {
                foreach ($porVersao as $version => $codes) {
                    $query->orWhere(fn ($pair) => $pair->where('item.catalog_version', $version)->whereIn('item.code', $codes));
                }
            })->count();
        if ($found !== count($porCodigo)) {
            $this->reject('catalogo_indisponivel_ou_codigo_invalido');
        }
        ksort($porCodigo, SORT_NUMERIC);

        return array_values($porCodigo);
    }

    private function authenticate(Request $request): array
    {
        $municipality = app(TenantContext::class)->current()?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);

        return [$municipality, $user];
    }

    private function authorize(Request $request, string $schoolId): User
    {
        [$municipality, $user] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        Gate::forUser($user)->authorize('viewMealAllergyNames', [$school, $municipality]);

        return $user;
    }

    private function audit(string $action, string $id, array $scope, string $status, string $inicio, ?string $fim, int $count, User $actor): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $id, null, [
            'id' => $id, ...$scope, 'status' => $status, 'valid_from' => $inicio, 'valid_until' => $fim, 'item_count' => $count,
        ], userId: $actor->id);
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
        throw ValidationException::withMessages(['orientacao' => $reason]);
    }
}
