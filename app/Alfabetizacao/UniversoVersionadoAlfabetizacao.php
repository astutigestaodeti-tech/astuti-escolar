<?php

namespace App\Alfabetizacao;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\SchoolYear;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Segunda leitura interna, sem recodificar o legado nem devolver observações individuais. */
final class UniversoVersionadoAlfabetizacao
{
    private const ETAPAS = [14, 15];

    public static function indisponivel(): array
    {
        return [
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'disponivel' => false,
            'estado_data_observada' => 'comprovada',
            'rotulo' => 'Rubrica pedagógica interna provisória da rede municipal. Não equivale ao ICA nem ao Saeb.',
            'unidade' => 'pessoas_distintas',
            'rubricas' => [],
            'escolas' => [],
            'rede' => null,
        ];
    }

    /** Exclusivamente dentro do retrato de UniversoAlfabetizacao, com a coorte já classificada. */
    public function coletar(array $escolas, SchoolYear $ano, string $corte, array $periodos, array $elegiveis): array
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() === 0) {
            throw new LogicException('A leitura versionada exige o retrato interno de alfabetização.');
        }
        // Limite civil exclusivo, sem depender do fuso da sessão PostgreSQL
        // nem truncar timestamps (a meia-noite seguinte pertence a outro dia).
        $limite = (new DateTimeImmutable($corte, new DateTimeZone('America/Sao_Paulo')))
            ->modify('+1 day')->format('Y-m-d H:i:sP');
        $rubricas = $this->rubricas($db, $limite);
        $ids = array_map(fn (array $item): string => $item[0]->vinculo, array_values($elegiveis));
        $registros = $this->registros($db, $escolas, $ano, $ids, $corte, $limite);
        $r = self::indisponivel();
        $r['disponivel'] = true;
        $r['rubricas'] = $rubricas;
        $unidades = array_fill_keys($escolas, $this->vazio($periodos, $rubricas));
        $rede = $this->vazio($periodos, $rubricas);

        foreach ($elegiveis as [$linha, $etapa]) {
            $porTermo = $registros->get($linha->vinculo, collect())->groupBy('term');
            $unidades[$linha->escola]['etapas'][$etapa]['elegiveis']++;
            $rede['etapas'][$etapa]['elegiveis']++;
            foreach ($periodos as $termo => $periodo) {
                if (! $periodo['disponivel']) {
                    continue;
                }
                $candidatas = $porTermo->get($termo, collect());
                $this->acumular($unidades[$linha->escola]['etapas'][$etapa]['bimestres'][$termo], $candidatas, $rubricas);
                $this->acumular($rede['etapas'][$etapa]['bimestres'][$termo], $candidatas, $rubricas);
            }
        }
        foreach ($unidades as $id => $unidade) {
            $r['escolas'][$id] = $this->finalizar($unidade);
        }
        $r['rede'] = $this->finalizar($rede);

        return $r;
    }

    private function rubricas(Connection $db, string $limite): array
    {
        $linhas = $db->table(RubricaAlfabetizacaoService::VERSIONS.' as r')
            ->join(RubricaAlfabetizacaoService::LEVELS.' as l', 'l.rubric_version_id', '=', 'r.id')
            ->where('r.status', 'published')->where('r.published_at', '<', $limite)
            ->orderBy('r.version')->orderBy('l.domain_code')->orderBy('l.level_code')
            ->get(['r.version', 'l.domain_code', 'l.level_code', 'l.label']);
        $r = [];
        foreach ($linhas as $linha) {
            $versao = (int) $linha->version;
            $r[$versao] ??= ['versao' => $versao, 'escrita' => [], 'leitura' => []];
            $dominio = (int) $linha->domain_code === 1 ? 'escrita' : 'leitura';
            $r[$versao][$dominio][(int) $linha->level_code] = $linha->label;
        }

        return $r;
    }

    private function registros(Connection $db, array $escolas, SchoolYear $ano, array $ids, string $corte, string $limite): Collection
    {
        // Escopo imutável da cadeia. Não filtrar observed_on antes de obter
        // a última revisão conhecida, inclusive quando corrige a data.
        $origem = $db->table(ObservacaoAlfabetizacaoService::TABLE)
            ->where('school_year_id', $ano->id)->whereIn('school_id', $escolas)->whereIn('enrollment_id', $ids)
            ->select('observation_id', 'revision', 'recorded_at', 'enrollment_id', 'school_id', 'school_year_id',
                'school_class_id', 'academic_period_id', 'term', 'rubric_version_id', 'observed_on', 'writing_level_code', 'reading_level_code');
        $cabecas = SelecaoObservacoesAlfabetizacao::ultimasRevisoes($origem, $limite);
        $alocacoes = EnrollmentAllocationHistory::atDate($corte)->where('school_year_id', $ano->id)
            ->whereIn('school_id', $escolas)->whereIn('enrollment_id', $ids)
            ->select('enrollment_id', 'school_id', 'school_year_id', 'inep_stage_code', 'class_inep_stage_code');
        $candidatas = $db->query()->fromSub($cabecas, 'o')
            ->join('student_enrollments as e', function (JoinClause $join): void {
                $join->on('e.id', '=', 'o.enrollment_id')->on('e.school_id', '=', 'o.school_id')->on('e.school_year_id', '=', 'o.school_year_id');
            })
            ->joinSub($alocacoes, 'a', function (JoinClause $join): void {
                $join->on('a.enrollment_id', '=', 'o.enrollment_id')->on('a.school_id', '=', 'o.school_id')->on('a.school_year_id', '=', 'o.school_year_id');
            })
            ->leftJoin('school_classes as t', function (JoinClause $join): void {
                $join->on('t.id', '=', 'o.school_class_id')->on('t.school_id', '=', 'o.school_id')
                    ->on('t.school_year_id', '=', 'o.school_year_id')->whereNull('t.deleted_at');
            })
            ->leftJoin('academic_periods as p', function (JoinClause $join): void {
                $join->on('p.id', '=', 'o.academic_period_id')->on('p.school_year_id', '=', 'o.school_year_id')
                    ->on('p.number', '=', 'o.term')->where('p.kind', '=', 'bimestre');
            })
            ->leftJoin(RubricaAlfabetizacaoService::VERSIONS.' as r', 'r.id', '=', 'o.rubric_version_id')
            ->select('o.enrollment_id', 'o.term', 'o.observed_on', 'r.version as versao', 'o.writing_level_code', 'o.reading_level_code')
            ->selectRaw(<<<'SQL'
                CASE
                    WHEN t.id IS NULL THEN 'escopo_da_observacao_nao_comprovado'
                    WHEN p.id IS NULL OR p.starts_on IS NULL OR p.ends_on IS NULL
                        OR o.observed_on NOT BETWEEN p.starts_on AND p.ends_on
                        OR o.observed_on > CAST(? AS date)
                        OR e.started_at IS NULL OR o.observed_on < e.started_at
                        OR (e.ended_at IS NOT NULL AND o.observed_on >= e.ended_at)
                        THEN 'data_fora_da_vigencia'
                    WHEN r.id IS NULL OR r.status <> 'published' OR r.published_at IS NULL
                        OR r.published_at >= CAST(? AS timestamptz) OR r.published_at > o.recorded_at
                        THEN 'rubrica_nao_comprovada'
                    WHEN NOT (
                        SELECT count(*) = 1 AND COALESCE(bool_and(
                            h.school_class_id = o.school_class_id AND h.class_type IN (6, 9)
                            AND (
                                (h.class_inep_stage_code IN (14, 15) AND
                                    (h.inep_stage_code IS NULL OR h.inep_stage_code = h.class_inep_stage_code))
                                OR (h.class_inep_stage_code IN (22, 23, 56) AND h.inep_stage_code IN (14, 15))
                            )
                            AND COALESCE(h.inep_stage_code, h.class_inep_stage_code) = COALESCE(a.inep_stage_code, a.class_inep_stage_code)
                        ), false)
                        FROM enrollment_class_allocations h
                        WHERE h.enrollment_id = o.enrollment_id AND h.school_id = o.school_id
                            AND h.school_year_id = o.school_year_id
                            AND h.valid_from <= o.observed_on AND (h.valid_until IS NULL OR h.valid_until > o.observed_on)
                    ) THEN 'alocacao_da_observacao_nao_comprovada'
                    ELSE NULL
                END AS motivo
                SQL, [$corte, $limite]);

        // Uma consulta de seleção em lote: ranking das cabeças admissíveis
        // pela data observada, mantendo empates para indeterminação.
        return SelecaoObservacoesAlfabetizacao::maisRecentes($candidatas)
            ->select('enrollment_id', 'term', 'motivo')
            ->selectRaw('CASE WHEN motivo IS NULL THEN versao END AS versao')
            ->selectRaw('CASE WHEN motivo IS NULL THEN writing_level_code END AS writing_level_code')
            ->selectRaw('CASE WHEN motivo IS NULL THEN reading_level_code END AS reading_level_code')
            ->get()->groupBy('enrollment_id');
    }

    private function dominios(): array
    {
        return ['somente_escrita' => 0, 'somente_leitura' => 0, 'ambos' => 0, 'nenhum' => 0];
    }

    private function vazio(array $periodos, array $rubricas): array
    {
        $grupos = [];
        foreach ($rubricas as $versao => $rubrica) {
            $grupos[$versao] = [
                'registradas' => 0,
                'dominios' => $this->dominios(),
                'escrita' => array_fill_keys(array_keys($rubrica['escrita']), 0),
                'leitura' => array_fill_keys(array_keys($rubrica['leitura']), 0),
            ];
        }
        $etapas = [];
        foreach (self::ETAPAS as $etapa) {
            $etapas[$etapa] = ['elegiveis' => 0, 'bimestres' => []];
            foreach ($periodos as $termo => $periodo) {
                $etapas[$etapa]['bimestres'][$termo] = [
                    'disponivel' => $periodo['disponivel'], 'motivo' => $periodo['motivo'],
                    'registradas' => 0, 'sem_registro' => 0, 'indeterminadas' => 0,
                    'dominios' => $this->dominios(), 'pendencias' => [], 'rubricas' => $grupos,
                ];
            }
        }

        return ['etapas' => $etapas];
    }

    private function acumular(array &$grupo, Collection $candidatas, array $rubricas): void
    {
        if ($candidatas->isEmpty()) {
            $grupo['sem_registro']++;

            return;
        }
        $validas = $candidatas->whereNull('motivo');
        if ($validas->count() !== 1) {
            $grupo['indeterminadas']++;
            $motivos = $validas->isEmpty() ? $candidatas->pluck('motivo')->unique()->all() : ['observacoes_concorrentes'];
            foreach ($motivos as $motivo) {
                $grupo['pendencias'][$motivo] = ($grupo['pendencias'][$motivo] ?? 0) + 1;
            }

            return;
        }
        $item = $validas->first();
        $versao = (int) $item->versao;
        $escrita = (int) $item->writing_level_code;
        $leitura = (int) $item->reading_level_code;
        if (! isset($rubricas[$versao]['escrita'][$escrita], $rubricas[$versao]['leitura'][$leitura])) {
            $grupo['indeterminadas']++;
            $grupo['pendencias']['rubrica_nao_comprovada'] = ($grupo['pendencias']['rubrica_nao_comprovada'] ?? 0) + 1;

            return;
        }
        $dominio = match (true) {
            $escrita > 0 && $leitura > 0 => 'ambos',
            $escrita > 0 => 'somente_escrita',
            $leitura > 0 => 'somente_leitura',
            default => 'nenhum',
        };
        $grupo['registradas']++;
        $grupo['dominios'][$dominio]++;
        $grupo['rubricas'][$versao]['registradas']++;
        $grupo['rubricas'][$versao]['dominios'][$dominio]++;
        $grupo['rubricas'][$versao]['escrita'][$escrita]++;
        $grupo['rubricas'][$versao]['leitura'][$leitura]++;
    }

    private function finalizar(array $unidade): array
    {
        $unidade['pessoas_distintas_elegiveis'] = array_sum(array_column($unidade['etapas'], 'elegiveis'));
        foreach ($unidade['etapas'] as &$etapa) {
            $n = $etapa['elegiveis'];
            foreach ($etapa['bimestres'] as &$bimestre) {
                $disponivel = $bimestre['disponivel'];
                $bimestre['elegiveis'] = $disponivel ? $n : null;
                $bimestre['nao_registradas'] = $disponivel ? $n - $bimestre['registradas'] : null;
                $this->finalizarDominios($bimestre, $disponivel, $n);
                foreach ($bimestre['rubricas'] as &$rubrica) {
                    $quantidade = $rubrica['registradas'];
                    $this->finalizarDominios($rubrica, $disponivel, $quantidade);
                    if (! $disponivel || $quantidade === 0) {
                        foreach (['escrita', 'leitura'] as $campo) {
                            $rubrica[$campo] = array_fill_keys(array_keys($rubrica[$campo]), null);
                        }
                    }
                    if (! $disponivel) {
                        $rubrica['registradas'] = null;
                    }
                }
                unset($rubrica);
                if (! $disponivel) {
                    foreach (['registradas', 'sem_registro', 'indeterminadas'] as $campo) {
                        $bimestre[$campo] = null;
                    }
                }
                ksort($bimestre['pendencias']);
            }
            unset($bimestre);
        }
        unset($etapa);

        return $unidade;
    }

    private function finalizarDominios(array &$grupo, bool $disponivel, int $denominador): void
    {
        $escrita = $grupo['dominios']['somente_escrita'] + $grupo['dominios']['ambos'];
        $leitura = $grupo['dominios']['somente_leitura'] + $grupo['dominios']['ambos'];
        $grupo['escrita_observada'] = $disponivel ? $escrita : null;
        $grupo['leitura_observada'] = $disponivel ? $leitura : null;
        $grupo['cobertura_escrita_pct'] = $disponivel && $denominador > 0 ? round(100 * $escrita / $denominador, 1) : null;
        $grupo['cobertura_leitura_pct'] = $disponivel && $denominador > 0 ? round(100 * $leitura / $denominador, 1) : null;
        if (! $disponivel) {
            $grupo['dominios'] = array_fill_keys(array_keys($grupo['dominios']), null);
        }
    }
}
