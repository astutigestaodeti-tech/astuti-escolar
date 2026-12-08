<?php

namespace App\Presenca;

use App\Attendance\CoberturaMensalPresenca;
use App\Attendance\DailyAttendancePath;
use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Fronteira de leitura do novo operador; nenhuma transmissão ao MEC. */
final class LeituraPresenca
{
    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly SchoolAccess $acesso,
        private readonly RegrasOficiais $regras,
        private readonly CoberturaMensalPresenca $cobertura,
        private readonly AuditTrail $auditoria,
    ) {}

    /** Somente unidades de gestão autorizadas; nenhum aluno, sem exigir RECENT. */
    public function escolas(Request $request): array
    {
        [$municipio, $usuario] = $this->ator($request, false);
        $ids = $this->acesso->manageableSchoolIds($usuario, $municipio);
        abort_if($ids === [], 403);
        $gate = Gate::forUser($usuario);
        if ($ids === null) {
            $gate->authorize('operatePresenca', [School::class, $municipio]);
        }
        $escolas = School::query()->where('status', 'active')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']);

        return $escolas->map(function (School $escola) use ($gate, $municipio): array {
            $gate->authorize('operatePresenca', [$escola, $municipio]);

            return ['id' => $escola->id, 'nome' => $escola->name];
        })->all();
    }

    /**
     * Período federal de coleta P1–P5, frequência mensal, não média bimestral.
     * Null de escola é rede (somente gestor municipal), sempre agrupada por escola.
     * Toda saída nominal exige RECENT real, inclusive quando não há calendário.
     */
    public function para(Request $request, int $exercicio, int $periodo, ?string $escola = null): array
    {
        [$municipio, $usuario] = $this->ator($request, true);
        $escolas = $this->escopo($request, $escola);
        abort_unless($exercicio >= 1 && $exercicio <= 9999 && $periodo >= 1 && $periodo <= 5, 422);
        $ano = SchoolYear::query()->where('year', $exercicio)->firstOrFail();
        $catalogo = $this->regras->carregar($exercicio);
        $estado = $catalogo['calendario']['estado'] ?? 'desconhecido';
        $janela = collect($catalogo['calendario']['periodos'] ?? [])->firstWhere('id', 'P'.$periodo);
        $oficial = $estado === 'oficial' && $janela !== null;
        $meses = [];
        $coberturas = [];
        if ($oficial) {
            $primeiro = CarbonImmutable::parse($janela['inicio']);
            $ultimo = CarbonImmutable::parse($janela['fim']);
            for ($mes = $primeiro->startOfMonth(); $mes->lte($ultimo); $mes = $mes->addMonth()) {
                $meses[$mes->month] = [
                    'inicio' => max($mes->toDateString(), $janela['inicio']),
                    'fim' => min($mes->endOfMonth()->toDateString(), $janela['fim']),
                ];
                // #421 já invoca #420 e inclui sua projeção por vínculo.
                // Consumir essa mesma evidência, sem uma segunda projeção nominal.
                $coberturas[$mes->month] = $this->cobertura->para(array_column($escolas, 'id'), $ano, $mes->month);
            }
        }

        $resultado = [];
        foreach ($escolas as $unidade) {
            $resultado[] = [
                'escola' => $unidade['id'],
                'nome_escola' => $unidade['nome'],
                'linhas' => $this->linhas($unidade['id'], $ano, $oficial ? $janela : null, $meses, $coberturas, ($catalogo['estado_regras'] ?? null) === 'oficial'),
            ];
        }

        // Falha de autorização ou auditoria impede qualquer saída nominal.
        [$atualMunicipio, $atualUsuario] = $this->ator($request, true);
        abort_unless($atualMunicipio->id === $municipio->id && $atualUsuario->id === $usuario->id
            && $this->escopo($request, $escola) === $escolas, 403);
        DB::connection('tenant')->transaction(function () use ($resultado, $exercicio, $periodo, $usuario): void {
            if ($resultado === []) {
                $this->auditoria->record('tenant', 'presenca.lista.viewed', 'presenca_lista', null, null, [
                    'school_id' => null, 'exercicio' => $exercicio, 'periodo' => $periodo, 'quantidade_linhas' => 0,
                ], userId: $usuario->id);
            }
            foreach ($resultado as $grupo) {
                $this->auditoria->record('tenant', 'presenca.lista.viewed', 'presenca_lista', $grupo['escola'], null, [
                    'school_id' => $grupo['escola'],
                    'exercicio' => $exercicio,
                    'periodo' => $periodo,
                    'quantidade_linhas' => count($grupo['linhas']),
                ], userId: $usuario->id);
            }
        });

        return [
            'exercicio' => $exercicio,
            'periodo' => $periodo,
            'estado_calendario' => $estado,
            'revisao_regras' => $catalogo['revisao'] ?? null,
            'meses' => array_keys($meses),
            'natureza_percentual' => 'frequencia_diaria_local',
            'aviso' => 'Apoio à conferência humana: frequência diária local, não cálculo federal homologado. Confirme o público, a conclusão da educação básica, o corte etário, a unidade e o arredondamento no Sistema Presença.',
            'escolas' => $resultado,
        ];
    }

    private function ator(Request $request, bool $nominal): array
    {
        $municipio = $this->contexto->current()?->fresh();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $this->segundoFator->isVerifiedWithoutBypass($request, $usuario)
            && (! $nominal || $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $usuario)), 403);

        return [$municipio, $usuario];
    }

    private function escopo(Request $request, ?string $escola): array
    {
        [$municipio, $usuario] = $this->ator($request, true);
        $gate = Gate::forUser($usuario);
        if ($escola === null) {
            $gate->authorize('operatePresenca', [School::class, $municipio]);

            return $this->escolas($request);
        }
        abort_unless(Str::isUuid($escola), 404);
        $unidade = School::query()->where('status', 'active')->findOrFail($escola);
        $gate->authorize('operatePresenca', [$unidade, $municipio]);

        return [['id' => $unidade->id, 'nome' => $unidade->name]];
    }

    private function linhas(string $escola, SchoolYear $ano, ?array $janela, array $meses, array $coberturas, bool $regrasOficiais): array
    {
        // Sem calendário federal: universo anual cadastrado nesta escola,
        // não uma seleção inferida de público/período federal.
        $inicio = $janela['inicio'] ?? $ano->start_date?->toDateString();
        $fim = $janela['fim'] ?? $ano->end_date?->toDateString();
        $db = DB::connection('tenant');
        $vinculos = $db->table('student_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->leftJoin('inep_identifiers as i', fn ($j) => $j->on('i.entity_id', '=', 's.id')->where('i.kind', InepIdentifier::STUDENT))
            ->where('e.school_id', $escola)->where('e.school_year_id', $ano->id)
            ->whereNull('e.deleted_at')->whereNull('s.deleted_at')->whereIn('e.status', DailyAttendancePath::STATUSES)
            ->when($inicio !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>=', $inicio)))
            ->when($fim !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $fim)))
            ->orderBy('s.full_name')->orderBy('s.id')->orderBy('e.id')
            ->get(['e.id', 'e.student_id', 'e.started_at', 'e.ended_at', 'e.status', 's.full_name', 's.birth_date', 'i.inep_code']);
        $porMes = [];
        $turmasIds = [];
        foreach ($coberturas as $mes => $cobertura) {
            $porMes[$mes] = collect($cobertura->get($escola)['vinculos'] ?? [])->groupBy('matricula');
            foreach ($porMes[$mes] as $grupo) {
                foreach ($grupo as $linha) {
                    foreach ($linha['turmas'] as $turma) {
                        $turmasIds[] = $turma['turma'];
                    }
                }
            }
        }
        $turmas = SchoolClass::query()->where('school_id', $escola)->where('school_year_id', $ano->id)
            ->whereIn('id', array_unique($turmasIds))->pluck('name', 'id');

        $linhas = [];
        $faixas = [];
        foreach ($vinculos->groupBy('student_id') as $vinculosAluno) {
            $pessoa = $vinculosAluno->first();
            $nomesTurmas = [];
            $frequencias = [];
            $motivo = $janela === null ? 'calendario_desconhecido' : null;
            if ($janela !== null) {
                $nascimento = $pessoa->birth_date;
                if ($nascimento === null || ! $regrasOficiais) {
                    $motivo = 'pendencia';
                } else {
                    if (! array_key_exists($nascimento, $faixas)) {
                        $faixas[$nascimento] = $this->situacaoEtaria($nascimento, $janela);
                    }
                    $motivo = $faixas[$nascimento];
                }
                foreach ($meses as $mes => $limites) {
                    $locais = $vinculosAluno->filter(fn ($v) => ($v->started_at === null || $v->started_at <= $limites['fim'])
                        && ($v->ended_at === null || $v->ended_at >= $limites['inicio']));
                    foreach ($locais as $vinculo) {
                        foreach ($porMes[$mes]->get($vinculo->id, collect()) as $evidencia) {
                            foreach ($evidencia['turmas'] as $turma) {
                                if ($turmas->has($turma['turma'])) {
                                    $nomesTurmas[$turma['turma']] = $turmas->get($turma['turma']);
                                }
                            }
                        }
                    }
                    $frequencias[] = ['mes' => $mes, ...$this->frequencia($ano, $limites, $locais, $porMes[$mes], $turmas, $motivo)];
                }
            }
            sort($nomesTurmas, SORT_STRING);
            // Construção explícita: não serializar modelos, projeção ou pendências de dias.
            $linhas[] = [
                'nome' => $pessoa->full_name,
                'codigo_inep' => $pessoa->inep_code,
                'turma' => $nomesTurmas === [] ? null : implode(' / ', array_unique($nomesTurmas)),
                'motivo' => $motivo,
                'frequencias' => $frequencias,
            ];
        }

        return $linhas;
    }

    /** Corte federal ainda não confirmado; só faixa estável no período pode ser usada. */
    private function situacaoEtaria(string $nascimento, array $janela): ?string
    {
        try {
            $inicio = $this->regras->faixaEm($nascimento, $janela['inicio']);
            $fim = $this->regras->faixaEm($nascimento, $janela['fim']);
        } catch (InvalidArgumentException) {
            return 'pendencia';
        }
        if ($inicio === null && $fim === null) {
            return 'fora_faixa_etaria';
        }
        if ($inicio === null || $fim === null || $inicio['estado_regras'] !== 'oficial'
            || $fim['estado_regras'] !== 'oficial' || $inicio['idade_minima'] !== $fim['idade_minima']
            || $inicio['percentual_minimo'] !== $fim['percentual_minimo']) {
            return 'pendencia';
        }

        return null;
    }

    private function frequencia(SchoolYear $ano, array $limites, Collection $locais, Collection $porVinculo, Collection $turmas, ?string $motivo): array
    {
        $resultado = ['percentual' => null, 'motivo' => $motivo];
        if ($motivo !== null) {
            return $resultado;
        }
        // Não lançar a parcela de um vínculo/transferência como mês inteiro;
        // nem um mês ainda em andamento, mesmo se a cobertura até hoje for completa.
        if ($locais->count() !== 1 || $ano->start_date === null || $ano->end_date === null) {
            return [...$resultado, 'motivo' => 'pendencia'];
        }
        $vinculo = $locais->first();
        $de = max($limites['inicio'], $ano->start_date->toDateString());
        $ate = min($limites['fim'], $ano->end_date->toDateString());
        if ($de > $ate || $vinculo->started_at === null || $vinculo->started_at > $de
            || ($vinculo->ended_at !== null && $vinculo->ended_at < $ate)
            || in_array($vinculo->status, ['deceased', 'completed'], true)) {
            return [...$resultado, 'motivo' => 'pendencia'];
        }
        if ($limites['fim'] >= today()->toDateString()) {
            return [...$resultado, 'motivo' => 'cobertura_parcial'];
        }
        $evidencias = $porVinculo->get($vinculo->id, collect());
        if ($evidencias->count() !== 1) {
            return [...$resultado, 'motivo' => 'pendencia'];
        }
        $c = $evidencias->first();
        $p = $c['projecao'];
        if ($p['aluno'] !== $vinculo->student_id || $p['matricula'] !== $vinculo->id
            || $c['pendencias'] !== [] || $p['pendencias'] !== [] || $c['fonte_divergente']
            || $c['dias_com_marcas_duplicadas'] !== 0) {
            return [...$resultado, 'motivo' => 'pendencia'];
        }
        if ($c['situacao'] !== 'completa' || $c['dias_esperados'] <= 0
            || $c['dias_sem_chamada'] !== 0 || $c['dias_sem_marca'] !== 0
            || $c['dias_com_marca_pendente'] !== 0 || $c['dias_com_marca'] !== $c['dias_esperados']) {
            return [...$resultado, 'motivo' => 'cobertura_parcial'];
        }
        // #420 mantém chamadas fora do calendário; se as contagens divergem,
        // não aproveitar seu percentual como se fosse apenas dia letivo.
        if ($p['dias_com_chamada'] !== $c['dias_esperados'] || $p['dias_com_chamada'] !== $p['presencas'] + $p['ausencias']
            || $p['percentual'] === null || $c['turmas'] === []
            || collect($c['turmas'])->contains(fn (array $t): bool => ! $turmas->has($t['turma']))) {
            return [...$resultado, 'motivo' => 'pendencia'];
        }

        // Percentual diário de apoio, sem presumir regra federal de arredondamento.
        return ['percentual' => 100 * $p['presencas'] / $p['dias_com_chamada'], 'motivo' => null];
    }
}
