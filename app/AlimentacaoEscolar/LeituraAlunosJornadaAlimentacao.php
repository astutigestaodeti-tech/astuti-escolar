<?php

namespace App\AlimentacaoEscolar;

use App\Audit\AuditTrail;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Fronteira de leitura N04. Nunca entregar a fotografia bruta à web. */
final class LeituraAlunosJornadaAlimentacao
{
    public function __construct(
        private readonly DiagnosticoAlimentacao $diagnostico,
        private readonly ProtecaoDeDivulgacao $protecao,
    ) {}

    /**
     * Escopo da execução vem do servidor, não do formulário. A seleção
     * de uma escola ou categoria nunca muda a máscara de suas células.
     * A fotografia somente leitura é própria, fora da transação N03.
     */
    public function consultar(Request $request, string $ano, string $dia, ?string $escola, ?string $filtro, array $esperado): array
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('A leitura N04 exige transação própria.');
        }
        $esperado = $this->normalizar($esperado);
        $before = $this->autorizar($request, $db, $escola, $filtro);
        abort_unless($before['escopo'] === $esperado, 403);
        $projecao = $db->transaction(function () use ($db, $request, $ano, $dia, $escola, $filtro, $before): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            abort_unless($this->autorizar($request, $db, $escola, $filtro) === $before, 403);
            $year = SchoolYear::query()->findOrFail($ano);
            $raw = $this->diagnostico->alunosJornadaNoRetrato(array_keys($before['escopo']), $year, $dia);
            $masked = $this->protecao->paraAlunosJornadaAlimentacao($raw);
            $result = [];
            foreach ($before['escopo'] as $id => $categorias) {
                foreach ($categorias as $codigo) {
                    $result[$id][$codigo] = $masked[$id][$codigo];
                }
            }

            return $result;
        });

        // Revalidar em fotografia nova após a leitura: uma revogação
        // concorrente não pode ser ocultada pelo snapshot anterior.
        return $db->transaction(function () use ($db, $request, $ano, $dia, $escola, $filtro, $before, $projecao): array {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            abort_unless($this->autorizar($request, $db, $escola, $filtro) === $before, 403);
            app(AuditTrail::class)->record('tenant', ExecucaoRefeicoesService::AUDIT_TYPE.'.expected_students_viewed',
                ExecucaoRefeicoesService::AUDIT_TYPE, null, null, [
                    'school_id' => $escola ?? $filtro, 'school_year_id' => $ano,
                    'service_on' => $dia, 'item_count' => count($projecao),
                ], userId: $before['ator']);
            abort_unless($this->autorizar($request, $db, $escola, $filtro) === $before, 403);

            return $projecao;
        }, 3);
    }

    private function autorizar(Request $request, Connection $db, ?string $escola, ?string $filtro): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && $actor->status === 'active'
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        if ($escola !== null) {
            abort_unless($filtro === null && (app(CardapioVersionadoService::class)->canManageLocalException($municipality, $actor, $escola)
                || in_array($escola, app(CozinhaAccess::class)->kitchenSchoolIds($actor, $municipality), true)), 403);
            abort_unless(School::query()->where('id', $escola)->where('status', 'active')->exists(), 403);
            $scope = [$escola => array_keys(CardapioVersionadoService::CATEGORIAS)];
        } else {
            $authority = app(AutoridadeTecnicaPnae::class);
            $today = today('America/Sao_Paulo')->toDateString();
            abort_unless($authority->hasIdentity($actor, $municipality) && $authority->canConfirm($db, $municipality, $actor, $today), 403);
            $scope = $authority->escopoExecucao($db, $municipality, $actor, $today);
            abort_unless($filtro === null || isset($scope[$filtro]), 403);
            if ($filtro !== null) {
                $scope = [$filtro => $scope[$filtro]];
            }
        }

        return ['municipio' => $municipality->id, 'banco' => $municipality->db_key, 'ator' => $actor->id, 'escopo' => $this->normalizar($scope)];
    }

    private function normalizar(array $scope): array
    {
        ksort($scope);
        foreach ($scope as &$categorias) {
            sort($categorias);
        }
        unset($categorias);

        return $scope;
    }
}
