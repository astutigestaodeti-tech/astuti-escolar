<?php

namespace App\TempoIntegral;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\IntegralPactTarget;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Universo curricular interno; não é apuração oficial de vagas ou presença. */
final class UniversoTempoIntegral
{
    private const INICIAIS = [14, 15, 16, 17, 18];

    private const FINAIS = [19, 20, 21, 41];

    private const EJA = [69, 70, 72];

    private const ETAPAS = ['creche', 'pre_escola', 'fundamental_iniciais', 'fundamental_finais', 'eja', 'sem_etapa'];

    private const ESTADOS = ['integral_comprovado', 'parcial_comprovado', 'inferido', 'desconhecido', 'divergente'];

    public function __construct(private readonly JornadaDaTurma $jornada) {}

    /** @param  list<string>  $escolas Escopo já autorizado pelo chamador. */
    public function para(array $escolas, SchoolYear $ano, string $corte): array
    {
        $ano->getConnectionName();
        $escolas = $this->validar($escolas, $corte);

        return $this->transacao(function () use ($escolas, $ano, $corte): array {
            return $this->coletar($escolas, $ano, $corte)['saida'];
        });
    }

    /**
     * Comparação anual da rede completa, nunca de uma escola isolada.
     * Sem duas fotografias comprovadas não classificar criação/conversão.
     * As identidades transitórias não escapam da transação.
     */
    public function comparar(array $escolas, SchoolYear $ano, string $corte,
        ?SchoolYear $anterior = null, ?string $corteAnterior = null): array
    {
        $ano->getConnectionName();
        $anterior?->getConnectionName();
        $escolas = $this->validar($escolas, $corte);
        if (($anterior === null) !== ($corteAnterior === null)) {
            throw new InvalidArgumentException('Informe o ano anterior e seu corte juntos.');
        }
        if ($corteAnterior !== null) {
            $this->validar($escolas, $corteAnterior);
            if ($corteAnterior >= $corte) {
                throw new InvalidArgumentException('O corte anterior deve anteceder o atual.');
            }
        }

        return $this->transacao(function () use ($escolas, $ano, $corte, $anterior, $corteAnterior): array {
            $atual = $this->coletar($escolas, $ano, $corte);
            $base = $anterior === null ? null : $this->coletar($escolas, $anterior, $corteAnterior);
            if ($base !== null && $base['saida']['ano_letivo'] !== $atual['saida']['ano_letivo'] - 1) {
                throw new InvalidArgumentException('A comparação exige o ano letivo imediatamente anterior.');
            }
            $comparacao = [
                'estado' => 'desconhecido', 'motivo' => 'linha_de_base_nao_comprovada',
                'novas_observadas' => null, 'conversoes' => null, 'continuidades' => null,
                'saidas' => null, 'transferencias' => null,
            ];
            if ($base !== null && $atual['saida']['escopo_rede_completo'] && $base['saida']['escopo_rede_completo']
                && $atual['saida']['estado'] === 'comprovado' && $base['saida']['estado'] === 'comprovado') {
                $comparacao = $this->compararPessoas($atual['pessoas'], $base['pessoas']);
            } elseif (! $atual['saida']['escopo_rede_completo']) {
                $comparacao['motivo'] = 'escopo_de_rede_incompleto';
            }

            return [
                'uso_interno' => true,
                'exige_projecao_de_divulgacao' => true,
                'atual' => $atual['saida'],
                'anterior' => $base['saida'] ?? null,
                'comparacao' => $comparacao,
            ];
        });
    }

    private function validar(array $escolas, string $corte): array
    {
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
        if ($data === false || $data->format('Y-m-d') !== $corte) {
            throw new InvalidArgumentException('Corte inválido.');
        }
        foreach ($escolas as $escola) {
            if (! is_string($escola) || ! Str::isUuid($escola)) {
                throw new InvalidArgumentException('Escola inválida.');
            }
        }

        $escolas = array_values(array_unique($escolas));
        sort($escolas);

        return $escolas;
    }

    private function transacao(callable $leitura): array
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('O universo de tempo integral exige transação própria de somente leitura.');
        }

        return $db->transaction(function () use ($db, $leitura): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $leitura();
        });
    }

    private function coletar(array $escolas, SchoolYear $ano, string $corte): array
    {
        $ano = SchoolYear::query()->findOrFail($ano->id);
        // Só IDs de escolas para conferir o escopo; não consultar nomes.
        $todas = School::query()->orderBy('id')->pluck('id')->all();
        if (array_diff($escolas, $todas) !== []) {
            throw new InvalidArgumentException('Escola indisponível no município.');
        }
        $redeCompleta = $escolas !== [] && $escolas === $todas;
        $disponivel = $corte <= today()->toDateString() && $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString();
        $saida = [
            'ano_letivo' => $ano->year,
            'corte' => $corte,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $disponivel,
            'escopo_rede_completo' => $redeCompleta,
            'estado' => 'desconhecido',
            'motivo' => $disponivel ? 'escopo_vazio' : 'corte_indisponivel',
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'rotulo' => 'Universo curricular local, não comprovação oficial de vagas ou presença.',
            'escolas' => [],
            'rede' => null,
            'metas' => null,
        ];
        if (! $disponivel || $escolas === []) {
            return ['saida' => $saida, 'pessoas' => []];
        }

        $linhas = $this->vinculos($escolas, $ano, $corte);
        $turmas = $linhas->filter(fn (object $l): bool => $l->turma_comprovada !== null
            && in_array((int) $l->class_type, [6, 9], true))->pluck('turma_comprovada')->unique()->values()->all();
        $jornadas = $this->jornada->noRetrato($ano, $turmas, $corte);
        $porEscola = array_fill_keys($escolas, $this->vazio());
        $rede = $this->vazio();
        $pessoas = [];
        foreach ($linhas as $linha) {
            // AEE e atividade complementar não são escolarização curricular.
            // Sem relação adicional comprovada não entram nem somam jornada.
            if (in_array((int) $linha->class_type, [4, 5], true) && $linha->turma_comprovada !== null
                && $this->janelaComprovada($linha)) {
                $porEscola[$linha->escola]['fora_escopo']++;
                $rede['fora_escopo']++;

                continue;
            }

            [$etapa, $estado, $motivo] = $this->classificar($linha, $jornadas);
            $this->acumular($porEscola[$linha->escola], $linha->pessoa, $etapa, $estado, $motivo);
            $this->acumular($rede, $linha->pessoa, $etapa, $estado, $motivo);
            if (in_array($estado, ['integral_comprovado', 'parcial_comprovado'], true)) {
                $pessoas[$linha->pessoa] = ['escola' => $linha->escola, 'estado' => $estado];
            }
        }
        foreach ($porEscola as $escola => $unidade) {
            $saida['escolas'][$escola] = $this->finalizar($unidade);
        }
        $saida['rede'] = $this->finalizar($rede);
        $comprovado = $corte === today()->toDateString()
            && $saida['rede']['vinculos'] === $saida['rede']['estados']['integral_comprovado']['vinculos']
                + $saida['rede']['estados']['parcial_comprovado']['vinculos'];
        $saida['estado'] = $comprovado ? 'comprovado' : 'desconhecido';
        $saida['motivo'] = $comprovado ? null : ($corte === today()->toDateString()
            ? 'universo_ou_jornada_nao_comprovados' : 'jornada_sem_vigencia_no_corte');

        // Meta administrativa da rede, não meta por escola. Ausente é null.
        if ($redeCompleta) {
            $metas = IntegralPactTarget::query()->where('school_year_id', $ano->id)
                ->pluck('target_enrollments', 'stage')->all();
            $saida['metas'] = [];
            foreach (array_slice(self::ETAPAS, 0, 4) as $etapa) {
                $saida['metas'][$etapa] = $metas[$etapa] ?? null;
            }
        }

        return ['saida' => $saida, 'pessoas' => $pessoas];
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
            ->select('e.school_id as escola', 'e.student_id as pessoa', 'e.started_at', 'e.ended_at', 'e.status',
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

    /** @return array{string, string, ?string} etapa, estado, pendência principal. */
    private function classificar(object $l, array $jornadas): array
    {
        if ((int) $l->conflito === 1) {
            // Não atribuir a pessoa a uma etapa/escola vencedora arbitrária.
            return ['sem_etapa', 'divergente', 'conflito_de_vinculos'];
        }
        if (! $this->janelaComprovada($l) || $l->turma_comprovada === null) {
            return ['sem_etapa', 'desconhecido', 'alocacao_nao_comprovada'];
        }
        if (! in_array((int) $l->class_type, [6, 9], true)) {
            return ['sem_etapa', 'desconhecido', 'tipo_curricular_nao_comprovado'];
        }
        [$etapa, $motivo] = $this->etapa($l);
        if ($motivo !== null) {
            return ['sem_etapa', 'desconhecido', $motivo];
        }
        $jornada = $jornadas[$l->turma_comprovada] ?? null;
        if ($jornada === null || $jornada['escola'] !== $l->escola) {
            throw new LogicException('Escopo da jornada divergente do vínculo.');
        }
        $estado = match ($jornada['estado']) {
            'comprovado' => $jornada['integral_comprovado'] ? 'integral_comprovado' : 'parcial_comprovado',
            'inferido' => 'inferido',
            'divergente' => 'divergente',
            'desconhecido' => 'desconhecido',
        };

        return [$etapa, $estado, match ($estado) {
            'integral_comprovado', 'parcial_comprovado' => null,
            'inferido' => 'jornada_inferida',
            'divergente' => 'jornada_divergente',
            default => 'jornada_nao_comprovada',
        }];
    }

    private function etapa(object $l): array
    {
        $turma = $l->class_inep_stage_code === null ? null : (int) $l->class_inep_stage_code;
        $individual = $l->inep_stage_code === null ? null : (int) $l->inep_stage_code;
        if ($turma === null || ($individual === null && in_array($turma, [3, 22, 23, 56], true))) {
            return [null, 'sem_etapa'];
        }
        $permitidas = match ($turma) {
            3 => [1, 2],
            22, 23 => [...self::INICIAIS, ...self::FINAIS],
            56 => [1, 2, ...self::INICIAIS, ...self::FINAIS],
            72 => self::EJA,
            default => [$turma],
        };
        if ($individual !== null && ! in_array($individual, $permitidas, true)) {
            return [null, 'etapa_divergente'];
        }
        $codigo = $individual ?? $turma;
        $etapa = match (true) {
            $codigo === 1 => 'creche',
            $codigo === 2 => 'pre_escola',
            in_array($codigo, self::INICIAIS, true) => 'fundamental_iniciais',
            in_array($codigo, self::FINAIS, true) => 'fundamental_finais',
            in_array($codigo, self::EJA, true) => 'eja',
            default => null,
        };

        return [$etapa, $etapa === null ? 'etapa_fora_escopo' : null];
    }

    private function celula(): array
    {
        return ['vinculos' => 0, '_pessoas' => []];
    }

    private function grupo(): array
    {
        return [...$this->celula(), 'estados' => array_fill_keys(self::ESTADOS, $this->celula()), 'pendencias' => []];
    }

    private function vazio(): array
    {
        return [...$this->grupo(), 'fora_escopo' => 0, 'etapas' => array_fill_keys(self::ETAPAS, $this->grupo())];
    }

    private function contar(array &$celula, string $pessoa): void
    {
        $celula['vinculos']++;
        $celula['_pessoas'][$pessoa] = true;
    }

    private function acumularGrupo(array &$grupo, string $pessoa, string $estado, ?string $motivo): void
    {
        $this->contar($grupo, $pessoa);
        $this->contar($grupo['estados'][$estado], $pessoa);
        if ($motivo !== null) {
            $grupo['pendencias'][$motivo] ??= $this->celula();
            $this->contar($grupo['pendencias'][$motivo], $pessoa);
        }
    }

    private function acumular(array &$unidade, string $pessoa, string $etapa, string $estado, ?string $motivo): void
    {
        $this->acumularGrupo($unidade, $pessoa, $estado, $motivo);
        $this->acumularGrupo($unidade['etapas'][$etapa], $pessoa, $estado, $motivo);
    }

    private function finalizar(array $grupo): array
    {
        $grupo['pessoas_distintas'] = count($grupo['_pessoas']);
        unset($grupo['_pessoas']);
        foreach (['estados', 'pendencias', 'etapas'] as $campo) {
            if (isset($grupo[$campo])) {
                foreach ($grupo[$campo] as &$celula) {
                    $celula = $this->finalizar($celula);
                }
                unset($celula);
            }
        }

        return $grupo;
    }

    /** Somente conjuntos internos de duas fotografias comprovadas da rede. */
    private function compararPessoas(array $atual, array $anterior): array
    {
        $r = ['estado' => 'comprovado', 'motivo' => null, 'novas_observadas' => 0,
            'conversoes' => 0, 'continuidades' => 0, 'saidas' => 0, 'transferencias' => 0];
        foreach ($atual as $id => $pessoa) {
            $antes = $anterior[$id] ?? null;
            if ($antes !== null && $antes['escola'] !== $pessoa['escola']) {
                $r['transferencias']++;
            }
            if ($pessoa['estado'] !== 'integral_comprovado') {
                continue;
            }
            $campo = match ($antes['estado'] ?? null) {
                null => 'novas_observadas',
                'parcial_comprovado' => 'conversoes',
                'integral_comprovado' => 'continuidades',
            };
            $r[$campo]++;
        }
        foreach ($anterior as $id => $pessoa) {
            if ($pessoa['estado'] === 'integral_comprovado' && ($atual[$id]['estado'] ?? null) !== 'integral_comprovado') {
                $r['saidas']++;
            }
        }

        return $r;
    }
}
