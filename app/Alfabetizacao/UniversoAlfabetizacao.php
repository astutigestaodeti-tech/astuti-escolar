<?php

namespace App\Alfabetizacao;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\SchoolYearReference;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\LiteracyAssessment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Retrato interno da coorte vigente; lançamento legado não é data de observação. */
final class UniversoAlfabetizacao
{
    private const ETAPAS = [14, 15];

    /** @param list<string> $escolas Escopo previamente autorizado pelo chamador. */
    public function para(array $escolas, SchoolYear $ano, string $corte): array
    {
        $ano->getConnectionName();
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
        if ($data === false || $data->format('Y-m-d') !== $corte) {
            throw new InvalidArgumentException('Corte inválido.');
        }
        foreach ($escolas as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Escola inválida.');
            }
        }
        $escolas = array_values(array_unique($escolas));
        sort($escolas);

        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('O universo de alfabetização exige transação própria de somente leitura.');
        }

        return $db->transaction(function () use ($db, $escolas, $ano, $corte): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->coletar($escolas, SchoolYear::query()->findOrFail($ano->id), $corte);
        });
    }

    private function coletar(array $escolas, SchoolYear $ano, string $corte): array
    {
        $existentes = School::query()->whereIn('id', $escolas)->pluck('id')->all();
        if (array_diff($escolas, $existentes) !== []) {
            throw new InvalidArgumentException('Escola indisponível no município.');
        }
        $disponivel = $ano->status !== 'planned' && $corte <= today()->toDateString()
            && $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString();
        $r = [
            'ano_letivo' => $ano->year,
            'referencia_ano' => SchoolYearReference::forYear($ano)->type,
            'corte' => $corte,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $disponivel,
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'unidade' => 'pessoas_distintas',
            'estado_data_observada' => 'desconhecido',
            'rotulo' => 'Sondagem interna provisória: coorte no corte, bimestre declarado e data de lançamento, não data observada; não é ICA nem Saeb.',
            'periodos' => [],
            'escolas' => [],
            'rede' => null,
            'versionadas' => UniversoVersionadoAlfabetizacao::indisponivel(),
        ];
        if (! $disponivel || $escolas === []) {
            return $r;
        }

        $periodos = AcademicPeriod::query()->where('school_year_id', $ano->id)
            ->where('kind', 'bimestre')->get(['number', 'starts_on', 'ends_on'])->keyBy('number');
        foreach (range(1, 4) as $termo) {
            $p = $periodos->get($termo);
            $inicio = $p?->starts_on?->toDateString();
            $fim = $p?->ends_on?->toDateString();
            $motivo = match (true) {
                $inicio === null || $fim === null || $fim < $inicio
                    || $inicio < $ano->start_date->toDateString() || $fim > $ano->end_date->toDateString() => 'bimestre_nao_comprovado',
                $inicio > $corte => 'bimestre_ainda_nao_iniciado',
                default => null,
            };
            $r['periodos'][$termo] = ['disponivel' => $motivo === null, 'motivo' => $motivo, 'inicio' => $inicio, 'fim' => $fim];
        }

        $linhas = $this->vinculos($escolas, $ano, $corte);
        $unidades = array_fill_keys($escolas, $this->vazio($r['periodos']));
        $rede = $this->vazio($r['periodos']);
        $elegiveis = [];
        foreach ($linhas as $linha) {
            [$etapa, $motivo] = $this->classificar($linha);
            if ($etapa === null) {
                if ($motivo === 'fora_escopo') {
                    $unidades[$linha->escola]['fora_escopo'][$linha->pessoa] = true;
                    $rede['fora_escopo'][$linha->pessoa] = true;
                } else {
                    $unidades[$linha->escola]['pendencias'][$motivo][$linha->pessoa] = true;
                    $rede['pendencias'][$motivo][$linha->pessoa] = true;
                }

                continue;
            }
            // Conflitos foram excluídos, logo uma pessoa só pode ser elegível uma vez.
            if (isset($elegiveis[$linha->pessoa])) {
                throw new LogicException('Pessoa elegível repetida no universo de alfabetização.');
            }
            $elegiveis[$linha->pessoa] = [$linha, $etapa];
        }

        $ids = array_map(fn (array $item): string => $item[0]->vinculo, array_values($elegiveis));
        // Histórico apenas dos vínculos elegíveis, nunca dos vínculos da escola
        // de origem de uma transferência. Sem nome, autor ou dados sensíveis.
        $historico = DB::connection('tenant')->table(EnrollmentAllocationHistory::TABLE)
            ->where('school_year_id', $ano->id)->whereIn('school_id', $escolas)
            ->whereIn('enrollment_id', $ids)->where('valid_from', '<=', $corte)
            ->get(['enrollment_id', 'school_id', 'school_class_id', 'class_inep_stage_code',
                'inep_stage_code', 'class_type', 'valid_from', 'valid_until'])->groupBy('enrollment_id');
        $sondagens = $this->sondagens($ids, $ano, $escolas);

        foreach ($elegiveis as [$linha, $etapa]) {
            $registros = $sondagens->get($linha->vinculo, collect())->groupBy('term');
            $alocacoes = $historico->get($linha->vinculo, collect());
            $unidades[$linha->escola]['etapas'][$etapa]['elegiveis']++;
            $rede['etapas'][$etapa]['elegiveis']++;
            foreach ($r['periodos'] as $termo => $periodo) {
                if (! $periodo['disponivel']) {
                    continue;
                }
                $items = $registros->get($termo, collect());
                // Registros criados após o corte não existiam naquela leitura.
                // Data nula permanece candidata incerta, jamais retrodatada.
                $items = $items->filter(fn (LiteracyAssessment $item): bool => $item->created_at === null
                    || $this->dia($item->created_at) <= $corte)->values();
                [$estado, $registro, $motivos] = $this->avaliacao($items, $linha, $etapa, $alocacoes, $periodo, $corte);
                $this->acumular($unidades[$linha->escola]['etapas'][$etapa]['bimestres'][$termo], $estado, $registro, $motivos);
                $this->acumular($rede['etapas'][$etapa]['bimestres'][$termo], $estado, $registro, $motivos);
            }
        }
        foreach ($unidades as $id => $unidade) {
            $r['escolas'][$id] = $this->finalizar($unidade);
        }
        $r['rede'] = $this->finalizar($rede);
        $r['versionadas'] = (new UniversoVersionadoAlfabetizacao)->coletar($escolas, $ano, $corte, $r['periodos'], $elegiveis);

        return $r;
    }

    private function vinculos(array $escolas, SchoolYear $ano, string $corte): Collection
    {
        $db = DB::connection('tenant');
        $alocacoes = EnrollmentAllocationHistory::atDate($corte)
            ->where('school_year_id', $ano->id)->whereIn('school_id', $escolas)
            ->select('enrollment_id', 'school_id', 'school_year_id', 'school_class_id',
                'inep_stage_code', 'class_inep_stage_code', 'class_type');

        // A mesma fronteira semiaberta do #407. Candidatos incertos não
        // são descartados silenciosamente; não ler turma atual do vínculo.
        return $db->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->leftJoinSub($alocacoes, 'a', function (JoinClause $join): void {
                $join->on('a.enrollment_id', '=', 'e.id')->on('a.school_id', '=', 'e.school_id')
                    ->on('a.school_year_id', '=', 'e.school_year_id');
            })
            ->leftJoin('school_classes as t', function (JoinClause $join): void {
                $join->on('t.id', '=', 'a.school_class_id')->on('t.school_id', '=', 'e.school_id')
                    ->on('t.school_year_id', '=', 'e.school_year_id')->whereNull('t.deleted_at');
            })
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->where(function (Builder $q) use ($corte): void {
                $q->whereNull('e.started_at')->orWhere(function (Builder $janela) use ($corte): void {
                    $janela->where('e.started_at', '<=', $corte)
                        ->where(fn (Builder $fim) => $fim->whereNull('e.ended_at')
                            ->orWhere('e.ended_at', '>', $corte)->orWhereColumn('e.ended_at', '<', 'e.started_at'));
                });
            })
            ->select('e.id as vinculo', 'e.school_id as escola', 'e.student_id as pessoa', 'e.started_at', 'e.ended_at', 'e.status',
                't.id as turma_comprovada', 'a.inep_stage_code', 'a.class_inep_stage_code', 'a.class_type')
            // Fora do escopo só o booleano de concorrência; nunca carregar
            // matrícula, escola ou atributos externos. Tipo adicional
            // comprovado não representa uma segunda matrícula curricular.
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM student_enrollments other
                    JOIN schools os ON os.id = other.school_id AND os.deleted_at IS NULL
                    WHERE other.student_id = e.student_id
                      AND other.school_year_id = e.school_year_id
                      AND other.id <> e.id AND other.deleted_at IS NULL
                      AND (other.started_at IS NULL OR (other.started_at <= ?
                        AND (other.ended_at IS NULL OR other.ended_at > ? OR other.ended_at < other.started_at)))
                      AND NOT EXISTS (
                        SELECT 1 FROM enrollment_class_allocations oa
                        JOIN school_classes ot ON ot.id = oa.school_class_id
                          AND ot.school_id = other.school_id AND ot.school_year_id = other.school_year_id
                          AND ot.deleted_at IS NULL
                        WHERE oa.enrollment_id = other.id AND oa.school_id = other.school_id
                          AND oa.school_year_id = other.school_year_id AND oa.class_type IN (4, 5)
                          AND oa.valid_from <= ? AND (oa.valid_until IS NULL OR oa.valid_until > ?)
                          AND other.started_at IS NOT NULL
                          AND (other.ended_at IS NULL AND other.status = 'active'
                            OR other.ended_at > other.started_at)
                      )
                ) AS integer) AS conflito
                SQL, [$corte, $corte, $corte, $corte])
            ->get();
    }

    private function janelaComprovada(object $l): bool
    {
        return $l->started_at !== null && ($l->ended_at === null
            ? $l->status === 'active' : $l->ended_at > $l->started_at);
    }

    private function classificar(object $linha): array
    {
        if ($linha->turma_comprovada !== null && $this->janelaComprovada($linha)
            && in_array((int) $linha->class_type, [4, 5], true)) {
            return [null, 'fora_escopo'];
        }
        if ((int) $linha->conflito === 1) {
            return [null, 'conflito_de_vinculos'];
        }
        if (! $this->janelaComprovada($linha) || $linha->turma_comprovada === null) {
            return [null, 'alocacao_nao_comprovada'];
        }

        return $this->etapa($linha);
    }

    private function etapa(object $a): array
    {
        if (! in_array((int) $a->class_type, [6, 9], true)) {
            return [null, 'tipo_curricular_nao_comprovado'];
        }
        $turma = $a->class_inep_stage_code === null ? null : (int) $a->class_inep_stage_code;
        $individual = $a->inep_stage_code === null ? null : (int) $a->inep_stage_code;
        if ($turma === null || ($individual === null && in_array($turma, [3, 22, 23, 56], true))) {
            return [null, 'sem_etapa'];
        }
        $permitidas = match ($turma) {
            3 => [1, 2],
            22, 23 => [14, 15, 16, 17, 18, 19, 20, 21, 41],
            56 => [1, 2, 14, 15, 16, 17, 18, 19, 20, 21, 41],
            72 => [69, 70, 72],
            default => [$turma],
        };
        if ($individual !== null && ! in_array($individual, $permitidas, true)) {
            return [null, 'etapa_divergente'];
        }
        $codigo = $individual ?? $turma;

        return in_array($codigo, self::ETAPAS, true) ? [$codigo, null] : [null, 'fora_escopo'];
    }

    private function sondagens(array $ids, SchoolYear $ano, array $escolas): Collection
    {
        // Para uma linha de turma externa ou arquivada, só o booleano
        // de incompatibilidade e o termo; categorias não saem do banco.
        return LiteracyAssessment::query()
            ->join('student_enrollments as e', 'e.id', '=', 'literacy_assessments.student_enrollment_id')
            ->join('school_classes as t', 't.id', '=', 'literacy_assessments.school_class_id')
            ->whereIn('e.id', $ids)->whereIn('e.school_id', $escolas)->where('e.school_year_id', $ano->id)
            ->select('literacy_assessments.student_enrollment_id', 'literacy_assessments.term',
                'literacy_assessments.created_at', 'literacy_assessments.updated_at')
            ->selectRaw('CASE WHEN t.school_id = e.school_id AND t.school_year_id = e.school_year_id AND t.deleted_at IS NULL THEN t.id ELSE NULL END AS school_class_id')
            ->selectRaw('CASE WHEN t.school_id = e.school_id AND t.school_year_id = e.school_year_id AND t.deleted_at IS NULL THEN literacy_assessments.writing ELSE NULL END AS writing')
            ->selectRaw('CASE WHEN t.school_id = e.school_id AND t.school_year_id = e.school_year_id AND t.deleted_at IS NULL THEN literacy_assessments.reading ELSE NULL END AS reading')
            ->selectRaw('CAST(t.school_id <> e.school_id AS integer) AS outra_escola')
            ->get()->groupBy('student_enrollment_id');
    }

    private function dia(Carbon $data): string
    {
        return $data->copy()->setTimezone(config('app.timezone'))->toDateString();
    }

    /**
     * Uma única observação admissível por pessoa/termo; sem dedup arbitrário.
     * Todos os registros legados carecem de data observada, inclusive os
     * admissíveis por evidência de lançamento. Os motivos podem coexistir.
     */
    private function avaliacao(Collection $items, object $linha, int $etapa, Collection $alocacoes, array $periodo, string $corte): array
    {
        if ($items->isEmpty()) {
            return ['sem_registro', null, []];
        }

        $motivos = ['avaliacao_sem_data'];
        if ($items->count() > 1) {
            $motivos[] = 'avaliacoes_concorrentes';
        }
        foreach ($items as $item) {
            if ((int) $item->outra_escola === 1) {
                $motivos[] = 'avaliacao_de_outra_escola';

                continue;
            }
            if ($item->school_class_id === null) {
                $motivos[] = 'escopo_da_avaliacao_nao_comprovado';

                continue;
            }
            if ($item->created_at === null || $item->updated_at === null) {
                $motivos[] = 'avaliacao_sem_data_de_lancamento';

                continue;
            }
            $criada = $this->dia($item->created_at);
            $alterada = $this->dia($item->updated_at);
            if ($alterada > $corte) {
                $motivos[] = 'avaliacao_revisada_apos_corte';

                continue;
            }
            if ($item->updated_at->lt($item->created_at) || $criada < $periodo['inicio']
                || $criada < $linha->started_at || ($linha->ended_at !== null && $alterada >= $linha->ended_at)) {
                $motivos[] = 'lancamento_fora_da_vigencia';

                continue;
            }
            if (! $this->alocacaoDaAvaliacao($alocacoes, $item, $etapa, $criada)
                || ! $this->alocacaoDaAvaliacao($alocacoes, $item, $etapa, $alterada)) {
                $motivos[] = 'alocacao_da_avaliacao_nao_comprovada';

                continue;
            }
            if (! array_key_exists((string) $item->writing, LiteracyAssessment::WRITING)
                || ! array_key_exists((string) $item->reading, LiteracyAssessment::READING)) {
                $motivos[] = 'rubrica_invalida';
            }
        }
        $motivos = array_values(array_unique($motivos));
        if (count($motivos) !== 1) {
            return ['indeterminada', null, $motivos];
        }

        return ['avaliada', $items->first(), $motivos];
    }

    private function alocacaoDaAvaliacao(Collection $alocacoes, LiteracyAssessment $item, int $etapa, string $dia): bool
    {
        $vigentes = $alocacoes->filter(fn (object $a): bool => $a->valid_from <= $dia
            && ($a->valid_until === null || $a->valid_until > $dia));
        if ($vigentes->count() !== 1) {
            return false;
        }
        $a = $vigentes->first();

        return $a->school_class_id === $item->school_class_id && $this->etapa($a) === [$etapa, null];
    }

    private function vazio(array $periodos): array
    {
        $etapas = [];
        foreach (self::ETAPAS as $etapa) {
            $etapas[$etapa] = ['elegiveis' => 0, 'bimestres' => []];
            foreach ($periodos as $termo => $periodo) {
                $etapas[$etapa]['bimestres'][$termo] = [
                    'disponivel' => $periodo['disponivel'],
                    'avaliadas' => 0, 'sem_registro' => 0, 'indeterminadas' => 0,
                    'escrita' => array_fill_keys(array_keys(LiteracyAssessment::WRITING), 0),
                    'leitura' => array_fill_keys(array_keys(LiteracyAssessment::READING), 0),
                    'pendencias' => [],
                ];
            }
        }

        return ['etapas' => $etapas, 'pendencias' => [], 'fora_escopo' => []];
    }

    private function acumular(array &$grupo, string $estado, ?LiteracyAssessment $item, array $motivos): void
    {
        if ($estado === 'avaliada') {
            $grupo['avaliadas']++;
            $grupo['escrita'][$item->writing]++;
            $grupo['leitura'][$item->reading]++;
        } elseif ($estado === 'sem_registro') {
            $grupo['sem_registro']++;
        } else {
            $grupo['indeterminadas']++;
        }
        foreach ($motivos as $motivo) {
            $grupo['pendencias'][$motivo] = ($grupo['pendencias'][$motivo] ?? 0) + 1;
        }
    }

    private function finalizar(array $unidade): array
    {
        $unidade['pessoas_distintas_elegiveis'] = array_sum(array_column($unidade['etapas'], 'elegiveis'));
        $unidade['fora_escopo'] = count($unidade['fora_escopo']);
        $unidade['pendencias'] = array_map('count', $unidade['pendencias']);
        ksort($unidade['pendencias']);
        foreach ($unidade['etapas'] as &$etapa) {
            $n = $etapa['elegiveis'];
            foreach ($etapa['bimestres'] as &$bimestre) {
                $a = $bimestre['avaliadas'];
                $bimestre['elegiveis'] = $bimestre['disponivel'] ? $n : null;
                $bimestre['nao_avaliadas'] = $bimestre['disponivel'] ? $n - $a : null;
                $bimestre['avaliadas_com_data_observada'] = null;
                $bimestre['cobertura_pct'] = $bimestre['disponivel'] && $n > 0 ? round(100 * $a / $n, 1) : null;
                $bimestre['escrita_alfabetica_pct'] = $a > 0 ? round(100 * $bimestre['escrita']['alphabetic'] / $a, 1) : null;
                if (! $bimestre['disponivel']) {
                    foreach (['avaliadas', 'sem_registro', 'indeterminadas'] as $campo) {
                        $bimestre[$campo] = null;
                    }
                }
                if ($a === 0) {
                    $bimestre['escrita'] = array_fill_keys(array_keys(LiteracyAssessment::WRITING), null);
                    $bimestre['leitura'] = array_fill_keys(array_keys(LiteracyAssessment::READING), null);
                }
                ksort($bimestre['pendencias']);
            }
            unset($bimestre);
        }
        unset($etapa);

        return $unidade;
    }
}
