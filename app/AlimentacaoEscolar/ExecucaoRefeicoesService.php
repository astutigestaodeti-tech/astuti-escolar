<?php

namespace App\AlimentacaoEscolar;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\SchoolYear;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ExecucaoRefeicoesService
{
    public const TABLE = 'pnae_meal_execution_versions';

    public const AUDIT_TYPE = 'pnae_meal_execution';

    public const LOCK_KEY = 0x4D454E5500000002;

    public const ESTADOS = [
        'planned' => 'Previsto',
        'produced' => 'Produzido',
        'served' => 'Servido',
        'zero' => 'Zero confirmado',
        'cancelled' => 'Cancelado',
        'not_recorded' => 'Não registrado',
    ];

    public const MOTIVOS_ZERO = [1 => 'Ausência de demanda', 2 => 'Preparo não disponibilizado', 3 => 'Interrupção durante o serviço', 4 => 'Outra contingência operacional'];

    public const MOTIVOS_CANCELAMENTO = [5 => 'Suspensão das atividades', 6 => 'Falta de insumo', 7 => 'Indisponibilidade de equipe ou equipamento', 8 => 'Contingência operacional'];

    public const MOTIVOS_REVISAO = [1 => 'Correção de contagem', 2 => 'Complementação de registro', 3 => 'Correção de situação'];

    public function registrar(
        Request $request,
        string $escola,
        string $versao,
        string $dia,
        int $refeicao,
        string $estado,
        ?int $previsto,
        ?int $produzido,
        ?int $servido,
        ?int $sobras,
        ?string $versaoServida,
        ?int $motivo,
        bool $confirmacao,
    ): string {
        return $this->gravar($request, $escola, $versao, $dia, $refeicao, null, null, $estado, $previsto, $produzido, $servido, $sobras, $versaoServida, $motivo, $confirmacao);
    }

    public function revisar(
        Request $request,
        string $escola,
        string $versao,
        string $dia,
        int $refeicao,
        string $anterior,
        int $motivoRevisao,
        string $estado,
        ?int $previsto,
        ?int $produzido,
        ?int $servido,
        ?int $sobras,
        ?string $versaoServida,
        ?int $motivo,
        bool $confirmacao,
    ): string {
        return $this->gravar($request, $escola, $versao, $dia, $refeicao, $anterior, $motivoRevisao, $estado, $previsto, $produzido, $servido, $sobras, $versaoServida, $motivo, $confirmacao);
    }

    private function gravar(
        Request $request, string $escola, string $versao, string $dia, int $refeicao,
        ?string $anterior, ?int $motivoRevisao, string $estado, ?int $previsto,
        ?int $produzido, ?int $servido, ?int $sobras, ?string $versaoServida, ?int $motivo, bool $confirmacao,
    ): string {
        return $this->operacao($request, $escola, function (Connection $db, User $actor, callable $check) use ($escola, $versao, $dia, $refeicao, $anterior, $motivoRevisao, $estado, $previsto, $produzido, $servido, $sobras, $versaoServida, $motivo, $confirmacao): string {
            $this->data($dia);
            if (! $confirmacao || $dia > today('America/Sao_Paulo')->toDateString()) {
                $this->recusar('confirmacao_ou_data_invalida');
            }
            abort_unless(Str::isUuid($versao), 404);
            $menu = $db->table(CardapioVersionadoService::MENUS)->where('id', $versao)->where('status', 'published')->first();
            if ($menu === null || $this->menu($db, $menu->school_year_id, (int) $menu->category_code, $dia)?->id !== $versao) {
                $this->recusar('versao_central_indisponivel');
            }
            $ano = $this->ano($db, $menu->school_year_id, $dia);
            if ($ano->status === 'completed' || $this->slot($menu, $dia, $refeicao) === null) {
                $this->recusar('refeicao_ou_ano_indisponivel');
            }
            $escopo = $this->escopo($escola, $versao, $dia, $refeicao);
            $head = $db->table(self::TABLE)->where($escopo)->orderByDesc('revision')->first();
            if ($head?->id !== $anterior || ($anterior !== null && ! isset(self::MOTIVOS_REVISAO[$motivoRevisao]))) {
                $this->recusar('revisao_desatualizada_ou_invalida');
            }
            foreach ([$previsto, $produzido, $servido, $sobras] as $n) {
                if ($n !== null && ($n < 0 || $n > 1000000)) {
                    $this->recusar('quantidade_invalida');
                }
            }
            $valido = match ($estado) {
                'planned' => $previsto !== null && $produzido === null && $servido === null && $sobras === null && $versaoServida === null && $motivo === null,
                'produced' => $produzido !== null && $produzido > 0 && $servido === null && $sobras === null && $versaoServida === null && $motivo === null,
                'served' => $servido !== null && $servido > 0 && $versaoServida !== null && $motivo === null,
                'zero' => $servido === 0 && $versaoServida === null && isset(self::MOTIVOS_ZERO[$motivo]),
                'cancelled' => $produzido === null && $servido === null && $sobras === null && $versaoServida === null && isset(self::MOTIVOS_CANCELAMENTO[$motivo]),
                default => false,
            };
            if (! $valido || ($sobras !== null && $produzido === null)
                || ($produzido !== null && ($servido ?? 0) + ($sobras ?? 0) > $produzido)) {
                $this->recusar('estado_ou_quantidades_incompativeis');
            }
            if ($versaoServida !== null && (! Str::isUuid($versaoServida)
                || ! $db->table(CardapioVersionadoService::SERVED)->where($escopo)->where('id', $versaoServida)->exists())) {
                $this->recusar('versao_servida_incompativel');
            }
            $revision = (int) ($head?->revision ?? 0) + 1;
            if ($revision > 2147483647) {
                $this->recusar('limite_revisoes');
            }
            $id = Str::uuid()->toString();
            $check();
            $db->table(self::TABLE)->insert([
                'id' => $id, ...$escopo, 'revision' => $revision, 'previous_version_id' => $anterior,
                'status' => $estado, 'planned_portions' => $previsto, 'produced_portions' => $produzido,
                'served_portions' => $servido, 'leftover_portions' => $sobras, 'served_version_id' => $versaoServida,
                'reason_code' => $motivo, 'revision_reason_code' => $motivoRevisao, 'recorded_by' => $actor->id,
            ]);
            $this->auditar($actor, $anterior === null ? 'recorded' : 'revised', $id, [
                ...$escopo, 'revision' => $revision, 'previous_version_id' => $anterior, 'status' => $estado,
                'school_year_id' => $menu->school_year_id, 'category_code' => (int) $menu->category_code,
            ]);

            return $id;
        });
    }

    /** Leitura operacional própria, não é relatório de divulgação. */
    public function consultarDia(Request $request, string $escola, string $ano, int $categoria, string $dia): array
    {
        return $this->operacao($request, $escola, function (Connection $db, User $actor, callable $check) use ($escola, $ano, $categoria, $dia): array {
            $this->data($dia);
            $year = $this->ano($db, $ano, $dia);
            if (! isset(CardapioVersionadoService::CATEGORIAS[$categoria])) {
                $this->recusar('categoria_invalida');
            }
            $menu = $this->menu($db, $ano, $categoria, $dia);
            $rows = [];
            foreach ($menu === null ? [] : json_decode($menu->slots, true, flags: JSON_THROW_ON_ERROR) as $slot) {
                if ($slot['day'] !== $dia) {
                    continue;
                }
                $scope = $this->escopo($escola, $menu->id, $dia, $slot['meal']);
                $technical = $db->table(CardapioVersionadoService::SERVED)->where($scope)->value('id');
                $history = $db->table(self::TABLE)->where($scope)->orderByDesc('revision')->get([
                    'id', 'revision', 'previous_version_id', 'status', 'planned_portions', 'produced_portions',
                    'served_portions', 'leftover_portions', 'served_version_id', 'reason_code', 'revision_reason_code', 'recorded_at',
                ])->map(fn (object $row): array => (array) $row)->all();
                $head = $history[0] ?? null;
                $rows[] = [
                    'meal_code' => $slot['meal'], 'estado' => $head['status'] ?? 'not_recorded',
                    'confirmacao_tecnica_id' => $technical, 'atual' => $head, 'historico' => $history,
                    'confirmacao_tecnica_sem_execucao_servida' => $technical !== null && ($head['status'] ?? null) !== 'served',
                ];
            }
            $esperados = app(DiagnosticoAlimentacao::class)->alunosEsperadosNoCorte($escola, $year, $categoria, $dia);
            $check();
            $this->auditar($actor, 'day_viewed', $menu?->id, [
                'school_id' => $escola, 'school_year_id' => $ano, 'category_code' => $categoria,
                'service_on' => $dia, 'item_count' => count($rows),
            ]);

            return ['menu_version_id' => $menu?->id, 'dia' => $dia, 'categoria' => $categoria,
                'alunos_esperados' => $esperados, 'refeicoes' => $rows];
        });
    }

    private function menu(Connection $db, string $ano, int $categoria, string $dia): ?object
    {
        return $db->table(CardapioVersionadoService::MENUS)->where('school_year_id', $ano)->where('category_code', $categoria)
            ->where('status', 'published')->where('valid_from', '<=', $dia)->where('valid_until', '>', $dia)
            ->orderByDesc('valid_from')->orderByDesc('revision')->first();
    }

    private function slot(object $menu, string $dia, int $refeicao): ?array
    {
        foreach (json_decode($menu->slots, true, flags: JSON_THROW_ON_ERROR) as $slot) {
            if ($slot['day'] === $dia && $slot['meal'] === $refeicao) {
                return $slot;
            }
        }

        return null;
    }

    private function escopo(string $escola, string $versao, string $dia, int $refeicao): array
    {
        return ['school_id' => $escola, 'menu_version_id' => $versao, 'service_on' => $dia, 'meal_code' => $refeicao];
    }

    private function ano(Connection $db, string $id, string $dia): SchoolYear
    {
        abort_unless(Str::isUuid($id), 404);
        $year = SchoolYear::query()->sharedLock()->findOrFail($id);
        if ($year->start_date === null || $year->end_date === null || $dia < $year->start_date->toDateString()
            || $dia > $year->end_date->toDateString() || $year->getConnectionName() !== $db->getName()) {
            $this->recusar('ano_letivo_indisponivel');
        }

        return $year;
    }

    private function operacao(Request $request, string $escola, callable $callback): mixed
    {
        abort_unless(Str::isUuid($escola), 404);
        [$municipality, $actor] = $this->identidade($request);
        $db = DB::connection('tenant');
        try {
            return $db->transaction(function () use ($db, $request, $escola, $municipality, $actor, $callback): mixed {
                foreach ([AtribuicaoNutricionistaService::LOCK_KEY, CardapioVersionadoService::LOCK_KEY, self::LOCK_KEY] as $key) {
                    $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [$key]);
                }
                $check = function () use ($db, $request, $escola, $municipality, $actor): void {
                    [$fresh, $user] = $this->identidade($request);
                    abort_unless($fresh->id === $municipality->id && $fresh->db_key === $municipality->db_key && $user->id === $actor->id, 403);
                    abort_unless(app(CardapioVersionadoService::class)->canManageLocalException($fresh, $user, $escola)
                        || in_array($escola, app(CozinhaAccess::class)->kitchenSchoolIds($user, $fresh), true), 403);
                    abort_unless($db->table('schools')->where('id', $escola)->where('status', 'active')->whereNull('deleted_at')->sharedLock()->first(['id']) !== null, 404);
                };
                $check();
                $result = $callback($db, $actor, $check);
                $check();

                return $result;
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23514', '23505', '23503', '22P02', '22007', '22008'], true)) {
                $this->recusar('fato_execucao_incompativel');
            }
            throw $exception;
        }
    }

    private function identidade(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && $actor->status === 'active'
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

        return [$municipality, $actor];
    }

    private function data(string $dia): void
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $dia, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->recusar('data_invalida');
        }
    }

    private function auditar(User $actor, string $action, ?string $id, array $metadata): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $id, null, $metadata, userId: $actor->id);
    }

    private function recusar(string $reason): never
    {
        throw ValidationException::withMessages(['execucao_refeicoes' => $reason]);
    }
}
