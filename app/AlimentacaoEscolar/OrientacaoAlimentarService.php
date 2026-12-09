<?php

namespace App\AlimentacaoEscolar;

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

/** Registro administrativo pendente. Não é prescrição nem autorização alimentar. */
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

    public function confirmar(Request $request, string $orientationId): never
    {
        // N02 do #429: não existe papel/atribuição da nutricionista RT.
        // Recusa uniforme, mesmo para UUID inexistente ou outra escola:
        // não consulta a orientação nem expõe sua existência.
        // A futura autorização técnica deverá exigir escopo, vigência,
        // atribuição explícita e 2FA real antes de qualquer transição.
        $this->reject('confirmacao_sem_autoridade_tecnica_configurada');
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
        // O papel web tem somente SELECT no catálogo. A FK composta
        // impede referência a código removido entre leitura e INSERT.
        $found = $db->table(self::CATALOG)->where(function ($query) use ($porVersao): void {
            foreach ($porVersao as $version => $codes) {
                $query->orWhere(fn ($pair) => $pair->where('catalog_version', $version)->whereIn('code', $codes));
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
