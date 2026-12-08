<?php

namespace App\Fundeb;

use App\Academics\CensusAgeGradeUniverse;
use App\Educacenso\UniversoDoCenso;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolInfrastructureCensus;
use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Universo potencial, interno à rede do tenant ativo. Não é a filtragem
 * federal, nem apuração de direito a repasse. Não expor sem autorização
 * e projeção de divulgação. Nenhuma linha individual sai deste serviço.
 */
final class UniversoFundeb
{
    private const INICIAIS = [14, 15, 16, 17, 18];

    private const FINAIS = [19, 20, 21, 41];

    private const EJA = [69, 70, 72];

    private const PENDENCIAS = [
        'alocacao_nao_comprovada', 'sem_etapa', 'etapa_divergente', 'sem_jornada',
        'dependencia_nao_comprovada', 'fora_escopo_municipal', 'tipo_fora_escopo',
        'segmento_sem_fator', 'vinculo_ambiguo', 'aee_sem_escolarizacao_comprovada', 'aee_multiplo',
    ];

    public function __construct(private readonly FontesOficiais $fontes) {}

    /** O chamador interno deve ter autorização de rede, não apenas de uma escola. */
    public function para(SchoolYear $ano): array
    {
        // Valida o vínculo da instância ao tenant ativo antes de usar seu ID.
        $ano->getConnectionName();
        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            // Não assumir isolamento de transação alheia nem mudar seus atributos.
            throw new LogicException('O universo Fundeb exige transação própria de somente leitura.');
        }

        return $db->transaction(function () use ($db, $ano): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $ano = SchoolYear::query()->findOrFail($ano->id);

            return $this->coletar($ano);
        });
    }

    private function coletar(SchoolYear $ano): array
    {
        $data = CensusAgeGradeUniverse::dataReferenciaCenso($ano->year)->toDateString();
        $catalogo = $this->fontes->carregar($ano->year);
        $fatores = $catalogo['fatores'] ?? [];
        $resultado = [
            'ano_letivo' => $ano->year,
            'exercicio_fontes' => $ano->year,
            'revisao_fontes' => $catalogo['revisao'] ?? null,
            'referencia' => $data,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $data <= today()->toDateString() && $ano->start_date !== null && $ano->end_date !== null
                && $data >= $ano->start_date->toDateString() && $data <= $ano->end_date->toDateString(),
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'escolas' => [],
            'rede' => $this->finalizar($this->vazio()),
        ];
        if (! $resultado['disponivel']) {
            return $resultado;
        }

        $escolas = School::query()->orderBy('id')->get(['id']);
        $universo = UniversoDoCenso::para($escolas, $ano, $data);
        // Campo 160 do registro 10 V6: oferta de educação escolar indígena.
        // Somente resposta estruturada do próprio ano; não carregar o questionário.
        $indigena = SchoolInfrastructureCensus::query()->where('census_year', $ano->year)
            ->whereIn('school_id', $escolas->pluck('id'))
            ->select('school_id')->selectRaw("answers->>'160' AS oferta_indigena")
            ->get()->pluck('oferta_indigena', 'school_id');

        $porEscola = [];
        foreach ($escolas as $escola) {
            $porEscola[$escola->id] = $this->vazio();
        }
        $rede = $this->vazio();
        $turmas = $universo->turmas->keyBy('id');
        $classificadas = $bases = $adicionais = [];
        foreach ($universo->matriculas as $matricula) {
            $a = $universo->alocacoes->get($matricula->id);
            $turma = $a === null ? null : $turmas->get($a->school_class_id);
            $escola = $universo->escolasCenso->get($matricula->school_id);
            $censo = $turma === null ? null : $universo->censos->get($turma->id);
            $motivo = match (true) {
                $escola?->administrative_dependency === null => 'dependencia_nao_comprovada',
                $escola->administrative_dependency !== 3 => 'fora_escopo_municipal',
                $a === null || $turma === null || $a->school_id !== $matricula->school_id
                    || $a->school_year_id !== $ano->id || $turma->school_id !== $matricula->school_id => 'alocacao_nao_comprovada',
                default => null,
            };
            $segmentos = [];
            if ($motivo === null) {
                [$motivo, $segmentos] = $this->segmentos(
                    $a,
                    $turma->daily_hours,
                    $censo?->special_class === true,
                    $escola->location_zone,
                    $escola->differentiated_location,
                    $indigena->get($matricula->school_id),
                    $universo->turmasSemEtapaComprovada->has($turma->id),
                    $fatores,
                );
            }
            // UUIDs transitórios só para deduplicação; nenhum sai no resultado.
            $aluno = $matricula->student_id;
            $classificadas[] = [$matricula->school_id, $aluno, $motivo, $segmentos];
            if ($motivo === null) {
                if ($segmentos[0] === 'aee') {
                    $adicionais[$aluno] = ($adicionais[$aluno] ?? 0) + 1;
                } else {
                    $bases[$aluno] = ($bases[$aluno] ?? 0) + 1;
                }
            }
        }

        foreach ($classificadas as [$escola, $aluno, $motivo, $segmentos]) {
            if ($motivo === null) {
                // Uma dupla escolarização não é automaticamente uma dupla
                // matrícula financiável. AEE comprovado é a exceção aqui.
                $motivo = match (true) {
                    ($bases[$aluno] ?? 0) > 1 => 'vinculo_ambiguo',
                    $segmentos[0] === 'aee' && ($bases[$aluno] ?? 0) !== 1 => 'aee_sem_escolarizacao_comprovada',
                    $segmentos[0] === 'aee' && $adicionais[$aluno] > 1 => 'aee_multiplo',
                    default => null,
                };
            }
            $this->acumular($porEscola[$escola], $aluno, $motivo, $segmentos, $fatores);
            $this->acumular($rede, $aluno, $motivo, $segmentos, $fatores);
        }

        foreach ($porEscola as $id => $contagens) {
            $resultado['escolas'][$id] = $this->finalizar($contagens);
        }
        $resultado['rede'] = $this->finalizar($rede);

        return $resultado;
    }

    /** @return array{?string, list<string>} Primeiro segmento base ou adicional; segundo, multiplicador. */
    private function segmentos(object $a, ?string $horas, bool $especial, ?int $zona, ?int $localizacao,
        mixed $ofertaIndigena, bool $etapaIncerta, array $fatores): array
    {
        $tipo = $a->class_type === null ? null : (int) $a->class_type;
        if ($tipo === null) {
            return ['sem_etapa', []];
        }
        if ($tipo === 5) {
            if ($etapaIncerta) {
                return ['alocacao_nao_comprovada', []];
            }

            // O AEE é adicional, não etapa curricular, nem jornada de escolarização.
            return $this->conferirFatores(['aee'], $fatores);
        }
        if (! in_array($tipo, [6, 9], true)) {
            return ['tipo_fora_escopo', []];
        }
        $turma = $a->class_inep_stage_code === null ? null : (int) $a->class_inep_stage_code;
        $individual = $a->inep_stage_code === null ? null : (int) $a->inep_stage_code;
        if ($turma === null || $etapaIncerta) {
            return ['sem_etapa', []];
        }
        // Segmentos multietapa só com etapa individual histórica compatível.
        // EJA 72 reúne dois segmentos com o mesmo fator.
        $permitidas = match ($turma) {
            3 => [1, 2],
            22, 23 => [...self::INICIAIS, ...self::FINAIS],
            56 => [1, 2, ...self::INICIAIS, ...self::FINAIS],
            72 => self::EJA,
            default => [$turma],
        };
        if ($individual !== null && ! in_array($individual, $permitidas, true)) {
            return ['etapa_divergente', []];
        }
        if ($individual === null && in_array($turma, [3, 22, 23, 56], true)) {
            return ['sem_etapa', []];
        }
        $etapa = $individual ?? $turma;
        if (! in_array($etapa, [1, 2, ...self::INICIAIS, ...self::FINAIS, ...self::EJA], true)) {
            return ['fora_escopo_municipal', []];
        }
        if ($horas === null || ! is_numeric($horas) || (float) $horas <= 0) {
            return ['sem_jornada', []];
        }
        $integral = (float) $horas >= 7;
        // Infantil permanece no segmento da etapa e jornada, inclusive classe
        // especial. Escolarização especial comprovada por classe especial
        // no Censo, nunca pela condição de saúde de um aluno em classe comum.
        $base = match (true) {
            $etapa === 1 => $integral ? 'creche_integral_publica' : 'creche_parcial_publica',
            $etapa === 2 => $integral ? 'pre_escola_integral_publica' : 'pre_escola_parcial_publica',
            $especial => 'educacao_especial',
            in_array($etapa, self::EJA, true) => 'eja',
            $integral => 'fundamental_integral',
            in_array($etapa, self::INICIAIS, true) => 'fundamental_parcial_anos_iniciais',
            default => 'fundamental_parcial_anos_finais',
        };
        // Precedência territorial. Não inferir pela raça, nome ou endereço.
        // A ausência do cadastro não é prova de que a modalidade não existe.
        $territorio = match (true) {
            $localizacao === 2 || in_array($ofertaIndigena, ['1', '2', '3'], true) => 'educacao_indigena',
            $localizacao === 3 => 'educacao_quilombola',
            $zona === 2 || in_array($localizacao, [1, 8], true) => 'educacao_campo',
            default => null,
        };

        return $this->conferirFatores($territorio === null ? [$base] : [$base, $territorio], $fatores);
    }

    private function conferirFatores(array $segmentos, array $fatores): array
    {
        foreach ($segmentos as $i => $segmento) {
            $tipo = $i === 1 ? 'multiplicador' : ($segmento === 'aee' ? 'adicional' : 'base');
            if (($fatores[$segmento]['tipo'] ?? null) !== $tipo) {
                return ['segmento_sem_fator', []];
            }
        }

        return [null, $segmentos];
    }

    private function vazio(): array
    {
        return [
            'candidatos' => 0,
            'matriculas' => 0,
            'matriculas_base' => 0,
            'matriculas_adicionais' => 0,
            'pendentes' => 0,
            'pendencias' => array_fill_keys(self::PENDENCIAS, 0),
            'alunos' => [],
            'segmentos' => [],
        ];
    }

    private function acumular(array &$total, string $aluno, ?string $motivo, array $segmentos, array $fatores): void
    {
        $total['candidatos']++;
        if ($motivo !== null) {
            $total['pendentes']++;
            $total['pendencias'][$motivo]++;

            return;
        }
        $total['matriculas']++;
        $total[$segmentos[0] === 'aee' ? 'matriculas_adicionais' : 'matriculas_base']++;
        $total['alunos'][$aluno] = true;
        foreach ($segmentos as $segmento) {
            $total['segmentos'][$segmento] ??= ['tipo' => $fatores[$segmento]['tipo'], 'matriculas' => 0, 'alunos' => []];
            $total['segmentos'][$segmento]['matriculas']++;
            $total['segmentos'][$segmento]['alunos'][$aluno] = true;
        }
    }

    private function finalizar(array $total): array
    {
        $total['alunos_distintos'] = count($total['alunos']);
        unset($total['alunos']);
        ksort($total['segmentos']);
        foreach ($total['segmentos'] as &$segmento) {
            $segmento['alunos_distintos'] = count($segmento['alunos']);
            unset($segmento['alunos']);
        }
        unset($segmento);

        return $total;
    }
}
