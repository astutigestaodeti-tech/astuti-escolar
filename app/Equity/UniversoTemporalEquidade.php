<?php

namespace App\Equity;

use App\Academics\CensusAgeGradeUniverse;
use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\SchoolYear;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Universo interno de cálculo, não publicação nem indicador oficial.
 * O chamador fornece escolas já autorizadas do tenant. As contagens exatas
 * ainda precisam de projeção de divulgação antes de chegar a uma tela/PDF.
 * Só a alocação tem vigência histórica; os atributos são os da emissão.
 */
final class UniversoTemporalEquidade
{
    public const RECORTES = [
        'raca' => ['branca', 'preta', 'parda', 'amarela', 'indigena', 'nao_declarada', 'sem_informacao'],
        'sexo' => ['female', 'male', 'sem_informacao'],
        'zona' => ['urban', 'rural', 'sem_informacao'],
        'deficiencia' => ['sim', 'nao'],
    ];

    private const PENDENCIAS = [
        'inicio_ausente', 'janela_invalida', 'vinculo_ambiguo', 'alocacao_nao_comprovada',
    ];

    /**
     * @param  list<string>  $escolas
     * @return array<string, mixed> Contagens por escola, nunca linhas individuais.
     */
    public function para(array $escolas, SchoolYear $ano, ?string $dataReferencia = null): array
    {
        $data = $dataReferencia ?? CensusAgeGradeUniverse::dataReferenciaCenso($ano->year)->toDateString();
        $resultado = [
            'ano_letivo' => $ano->year,
            'referencia' => $data,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $this->referenciaDisponivel($ano, $data),
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'escolas' => [],
        ];
        if (! $resultado['disponivel'] || $escolas === []) {
            return $resultado;
        }

        $linhas = $this->linhasNaReferencia($escolas, $ano, $data);

        foreach ($linhas as $linha) {
            $resultado['escolas'][$linha->escola] ??= $this->contagensVazias();
            if ($linha->candidato === null) {
                continue;
            }

            $escola = &$resultado['escolas'][$linha->escola];
            $motivo = $this->pendenciaDaLinha($linha);
            $escola['candidatos']++;
            if ($motivo !== null) {
                $escola['pendentes']++;
                $escola['pendencias'][$motivo]++;
                unset($escola);

                continue;
            }

            $escola['vigentes']++;
            $snapshot = [
                'turma' => $linha->school_class_id,
                'etapa_individual' => $linha->inep_stage_code === null ? null : (int) $linha->inep_stage_code,
                'etapa_turma' => $linha->class_inep_stage_code === null ? null : (int) $linha->class_inep_stage_code,
                'tipo' => $linha->class_type === null ? null : (int) $linha->class_type,
            ];
            // Códigos ausentes continuam nulos. Não inferir etapa/tipo nem
            // resolver regras de elegibilidade de etapas nesta fase.
            $chave = implode('|', $snapshot);
            $escola['alocacoes'][$chave] ??= [...$snapshot, 'quantidade' => 0];
            $escola['alocacoes'][$chave]['quantidade']++;

            foreach ($this->recortesDaLinha($linha) as $dimensao => $grupo) {
                $escola['recortes'][$dimensao][$grupo]++;
                // "nao" na educação especial significa SEM REGISTRO de
                // condição, não declaração de inexistência de deficiência.
                $cobertura = match (true) {
                    $grupo === 'nao_declarada' => 'nao_declarado',
                    $grupo === 'sem_informacao', $dimensao === 'deficiencia' && $grupo === 'nao' => 'nao_informado',
                    default => 'informado',
                };
                $escola['cobertura'][$dimensao][$cobertura]++;
            }
            if (in_array($linha->race_color, ['preta', 'parda', 'indigena'], true)) {
                $escola['raca_agregada_ppi']++;
            }
            unset($escola);
        }

        foreach ($resultado['escolas'] as &$escola) {
            ksort($escola['alocacoes']);
            $escola['alocacoes'] = array_values($escola['alocacoes']);
        }
        unset($escola);
        ksort($resultado['escolas']);

        return $resultado;
    }

    /**
     * Mapa transitório de candidatos na referência, com a mesma classificação
     * de vigência de para(). Uso exclusivamente interno de cálculo.
     * Pendentes não integram o universo comprovado.
     *
     * @param  list<string>  $escolas
     * @return Collection<string, Collection<int, array{matricula: string, turma: ?string, pendencia: ?string}>>
     */
    public function vinculosNaReferencia(array $escolas, SchoolYear $ano, string $data): Collection
    {
        if (! $this->referenciaDisponivel($ano, $data) || $escolas === []) {
            return collect();
        }

        return $this->linhasNaReferencia($escolas, $ano, $data, true)->groupBy('escola')
            ->map(fn (Collection $linhas): Collection => $linhas->whereNotNull('candidato')->map(fn (object $linha): array => [
                'matricula' => $linha->vinculo,
                'turma' => $linha->school_class_id,
                'pendencia' => $this->pendenciaDaLinha($linha),
            ])->values());
    }

    public function referenciaDisponivel(SchoolYear $ano, string $data): bool
    {
        $validada = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        if ($validada === false || $validada->format('Y-m-d') !== $data) {
            throw new InvalidArgumentException('Data de referência inválida.');
        }

        return $data <= today()->toDateString()
            && $ano->start_date !== null && $ano->end_date !== null
            && $data >= $ano->start_date->toDateString() && $data <= $ano->end_date->toDateString();
    }

    private function linhasNaReferencia(array $escolas, SchoolYear $ano, string $data, bool $identificarVinculo = false): Collection
    {
        $db = DB::connection('tenant');
        // Mesma fronteira exclusiva de encerramento do Censo e atDate do
        // #407. Início ausente e intervalos invertidos são candidatos
        // pendentes, não evidência de vigência. Intervalo vazio não vigora.
        $alocacoes = EnrollmentAllocationHistory::atDate($data)
            ->where('school_year_id', $ano->id)->whereIn('school_id', $escolas)
            ->select('enrollment_id', 'school_id', 'school_year_id', 'school_class_id',
                'inep_stage_code', 'class_inep_stage_code', 'class_type');
        $candidatos = $db->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->leftJoinSub($alocacoes, 'a', function (JoinClause $join): void {
                $join->on('a.enrollment_id', '=', 'e.id')->on('a.school_id', '=', 'e.school_id')
                    ->on('a.school_year_id', '=', 'e.school_year_id');
            })
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->where(function (Builder $q) use ($data): void {
                $q->whereNull('e.started_at')->orWhere(function (Builder $window) use ($data): void {
                    $window->where('e.started_at', '<=', $data)
                        ->where(fn (Builder $end) => $end->whereNull('e.ended_at')
                            ->orWhere('e.ended_at', '>', $data)
                            ->orWhereColumn('e.ended_at', '<', 'e.started_at'));
                });
            })
            ->select('e.school_id', 'e.started_at', 'e.ended_at', 'e.status',
                'a.school_class_id', 'a.inep_stage_code', 'a.class_inep_stage_code', 'a.class_type')
            ->selectRaw('1 AS candidato')
            // Mesmo teste conservador de concorrência do CensusAgeGradeUniverse.
            // Outra escola só fornece o booleano de conflito, nunca suas linhas.
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM student_enrollments other
                    JOIN schools os ON os.id = other.school_id AND os.deleted_at IS NULL
                    WHERE other.student_id = e.student_id
                      AND other.school_year_id = e.school_year_id
                      AND other.id <> e.id AND other.deleted_at IS NULL
                      AND (other.started_at IS NULL OR other.started_at <= ?)
                      AND (other.ended_at IS NULL OR other.ended_at > ?)
                ) AS integer) AS conflito
                SQL, [$data, $data]);

        if ($identificarVinculo) {
            // A seleção temporal interna não precisa de nenhum atributo.
            $candidatos->addSelect('e.id as vinculo');
        } else {
            $candidatos->leftJoin('student_special_education as se', 'se.student_id', '=', 'p.id')
                ->addSelect('p.race_color', 'p.sex', 'p.residence_zone')
                ->selectRaw('CAST(COALESCE(jsonb_array_length(se.conditions), 0) > 0 AS integer) AS especial');
        }

        // Uma única instrução SELECT fornece inclusive escolas sem vínculos.
        // Nunca selecionar turma atual, nome, identificação de pessoa,
        // auditoria, conteúdo de educação especial ou dados de outras escolas.
        // O ID do vínculo só é selecionado para a associação interna.
        $linhas = $db->table('schools as school')
            ->leftJoinSub($candidatos, 'c', 'c.school_id', '=', 'school.id')
            ->whereIn('school.id', $escolas)->whereNull('school.deleted_at')
            ->select('school.id as escola', 'c.candidato', 'c.started_at', 'c.ended_at', 'c.status',
                'c.school_class_id', 'c.inep_stage_code', 'c.class_inep_stage_code', 'c.class_type', 'c.conflito');
        if ($identificarVinculo) {
            $linhas->addSelect('c.vinculo');
        } else {
            $linhas->addSelect('c.race_color', 'c.sex', 'c.residence_zone', 'c.especial');
        }

        return $linhas->get();
    }

    private function pendenciaDaLinha(object $linha): ?string
    {
        return match (true) {
            $linha->started_at === null => 'inicio_ausente',
            $linha->ended_at !== null && $linha->ended_at < $linha->started_at => 'janela_invalida',
            (int) $linha->conflito === 1 || ($linha->status !== 'active' && $linha->ended_at === null) => 'vinculo_ambiguo',
            $linha->school_class_id === null => 'alocacao_nao_comprovada',
            default => null,
        };
    }

    /**
     * Associação interna para agregar evidência temporal já selecionada.
     * Os vínculos devem vir de um serviço de vigência no período (não da
     * fotografia de um único dia). Nunca entregar este mapa a uma saída.
     * Para cobertura cadastral, somente a presença da linha de educação
     * especial importa. O padrão anterior continua distinguindo condições
     * registradas para os demais consumidores.
     *
     * @param  list<string>  $escolas
     * @param  list<string>  $vinculos
     * @return Collection<string, array{escola: string, recortes: array<string, string>}>
     */
    public function recortesParaVinculos(array $escolas, SchoolYear $ano, array $vinculos, bool $somenteRegistroEducacaoEspecial = false): Collection
    {
        // Uma ligação por lista, inclusive em redes grandes, sem limite de
        // parâmetros por matrícula. Nenhum identificador de pessoa é lido.
        return DB::connection('tenant')->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->leftJoin('student_special_education as se', 'se.student_id', '=', 'p.id')
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->whereRaw('e.id IN (SELECT value::uuid FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [
                json_encode(array_values($vinculos), JSON_THROW_ON_ERROR),
            ])
            ->select('e.id', 'e.school_id', 'p.race_color', 'p.sex', 'p.residence_zone')
            ->selectRaw($somenteRegistroEducacaoEspecial
                ? 'CAST(se.student_id IS NOT NULL AS integer) AS especial'
                : 'CAST(COALESCE(jsonb_array_length(se.conditions), 0) > 0 AS integer) AS especial')
            ->get()->mapWithKeys(fn (object $linha): array => [
                $linha->id => ['escola' => $linha->school_id, 'recortes' => $this->recortesDaLinha($linha)],
            ]);
    }

    private function recortesDaLinha(object $linha): array
    {
        $recortes = [];
        foreach ([
            'raca' => $linha->race_color,
            'sexo' => $linha->sex,
            'zona' => $linha->residence_zone,
            'deficiencia' => (int) $linha->especial === 1 ? 'sim' : 'nao',
        ] as $dimensao => $valor) {
            $recortes[$dimensao] = in_array($valor, self::RECORTES[$dimensao], true) ? $valor : 'sem_informacao';
        }

        return $recortes;
    }

    private function contagensVazias(): array
    {
        $recortes = $cobertura = [];
        foreach (self::RECORTES as $dimensao => $grupos) {
            $recortes[$dimensao] = array_fill_keys($grupos, 0);
            $cobertura[$dimensao] = ['informado' => 0, 'nao_informado' => 0, 'nao_declarado' => 0];
        }

        return [
            'candidatos' => 0,
            'vigentes' => 0,
            'pendentes' => 0,
            'pendencias' => array_fill_keys(self::PENDENCIAS, 0),
            'alocacoes' => [],
            'recortes' => $recortes,
            'cobertura' => $cobertura,
            'raca_agregada_ppi' => 0,
        ];
    }
}
