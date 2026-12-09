<?php

namespace App\TempoIntegral;

use App\Census\CensusReadiness;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Semana de permanência ofertada cadastrada; não comprova frequência individual. */
final class JornadaDaTurma
{
    public const MINUTOS_INTEGRAL = 420;

    // weekly_counts usa ISO: segunda=0 ... domingo=6.
    private const DIAS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * IDs de turmas previamente autorizadas no tenant, de um mesmo ano.
     * Não recebe lista de alunos, nem usa nomes de turma para inferir jornada.
     *
     * @param  list<string>  $turmas
     */
    public function para(SchoolYear $ano, array $turmas, string $corte): array
    {
        $turmas = $this->validar($ano, $turmas, $corte);
        if ($turmas === []) {
            return [];
        }

        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('A leitura da jornada exige transação própria de somente leitura.');
        }

        return $db->transaction(function () use ($db, $ano, $turmas, $corte): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->coletar($ano, $turmas, $corte);
        });
    }

    /**
     * Composição interna com outro produtor: a mesma fotografia, sem
     * iniciar transação aninhada nem mudar o isolamento do chamador.
     * Mesmo lote vazio executa as consultas fixas nesta entrada.
     *
     * @param  list<string>  $turmas
     */
    public function noRetrato(SchoolYear $ano, array $turmas, string $corte): array
    {
        $turmas = $this->validar($ano, $turmas, $corte);
        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('A jornada composta exige uma transação de leitura ativa.');
        }
        $modo = $db->selectOne("SELECT current_setting('transaction_isolation') AS isolamento, current_setting('transaction_read_only') AS leitura");
        if ($modo->isolamento !== 'repeatable read' || $modo->leitura !== 'on') {
            throw new LogicException('A jornada composta exige REPEATABLE READ READ ONLY.');
        }

        return $this->coletar($ano, $turmas, $corte);
    }

    private function validar(SchoolYear $ano, array $turmas, string $corte): array
    {
        $ano->getConnectionName();
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
        if ($data === false || $data->format('Y-m-d') !== $corte) {
            throw new InvalidArgumentException('Corte de jornada inválido.');
        }
        foreach ($turmas as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Turma inválida.');
            }
        }

        return array_values(array_unique($turmas));
    }

    private function coletar(SchoolYear $ano, array $turmas, string $corte): array
    {
        $ano = SchoolYear::query()->findOrFail($ano->id);
        $classes = SchoolClass::query()->where('school_year_id', $ano->id)->whereIn('id', $turmas)
            ->orderBy('id')->get(['id', 'school_id', 'school_year_id', 'daily_hours', 'shift']);
        if ($classes->count() !== count($turmas)) {
            throw new InvalidArgumentException('Turma indisponível no ano letivo informado.');
        }

        $dentroDoAno = $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString();
        // Uma única consulta para Censo e versão vigente, inclusive quando
        // o Censo não existe. Agrega os intervalos por versão no PostgreSQL,
        // sem N+1, sem alterar o número fixo de consultas da leitura legada.
        $censos = DB::connection('tenant')->table('school_classes as t')
            ->where('t.school_year_id', $ano->id)->whereIn('t.id', $turmas)
            ->leftJoin('school_class_census as c', 'c.school_class_id', '=', 't.id')
            ->leftJoin(HistoricoJornadaService::VERSIONS.' as v', function ($join) use ($corte, $dentroDoAno): void {
                $join->on('v.school_class_id', '=', 't.id')->on('v.school_id', '=', 't.school_id')
                    ->on('v.school_year_id', '=', 't.school_year_id')
                    ->where('v.valid_from', '<=', $corte)
                    ->where(fn ($q) => $q->whereNull('v.valid_until')->orWhere('v.valid_until', '>', $corte));
                if (! $dentroDoAno) {
                    $join->whereRaw('1 = 0');
                }
            })
            ->select(['t.id as school_class_id', 'c.mediation', 'c.alternance', 'v.id as history_id',
                'v.mediation as history_mediation', 'v.alternance as history_alternance',
                ...array_map(fn (string $dia): string => 'c.schedule_'.$dia, self::DIAS)])
            ->selectRaw(<<<'SQL'
                CASE WHEN v.id IS NOT NULL THEN (
                    SELECT COALESCE(jsonb_agg(jsonb_build_array(i.weekday, i.start_minute, i.end_minute)
                        ORDER BY i.weekday, i.start_minute), '[]'::jsonb)
                    FROM school_class_schedule_intervals i
                    WHERE i.version_id = v.id AND i.school_class_id = t.id
                ) END AS history_intervals
                SQL)
            ->get()->keyBy('school_class_id');

        // Mesmo critério de LessonForecast: a versão mais recente por
        // início substitui a anterior; não retornar à anterior se vencida.
        $grades = WeeklyLessonSchedule::query()->whereIn('school_class_id', $turmas)
            ->where('starts_on', '<=', $corte)->orderByDesc('starts_on')->orderByDesc('version')
            ->get(['school_class_id', 'version', 'starts_on', 'ends_on', 'lesson_minutes', 'weekly_counts'])
            ->groupBy('school_class_id');

        $atual = $corte === today()->toDateString()
            && $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString();
        $resultado = [];
        foreach ($classes as $turma) {
            $censo = $censos->get($turma->id);
            $versao = $grades->get($turma->id)?->first();
            $versao = $versao !== null && $versao->ends_on->toDateString() >= $corte ? $versao : null;
            $grade = $versao === null ? null : [
                'lesson_minutes' => $versao->lesson_minutes,
                'weekly_counts' => $versao->weekly_counts,
            ];
            $fonte = 'cadastro_atual';
            $horarios = [];
            if ($censo?->history_id !== null) {
                $fonte = 'historico_versionado';
                foreach (json_decode($censo->history_intervals, true, flags: JSON_THROW_ON_ERROR) as [$dia, $inicio, $fim]) {
                    $horarios[self::DIAS[$dia - 1]][] = sprintf('%02d:%02d-%02d:%02d',
                        intdiv($inicio, 60), $inicio % 60, intdiv($fim, 60), $fim % 60);
                }
                // Nunca misturar turno, daily_hours ou mediação atuais
                // com a versão; somente a grade já vigente no corte.
                $leitura = $this->avaliar($horarios, $grade,
                    mediacao: $censo->history_mediation === null ? null : (int) $censo->history_mediation,
                    alternancia: $censo->history_alternance === null ? null : (bool) $censo->history_alternance,
                    fimDoDia: true);
            } else {
                if ($atual && $censo !== null) {
                    foreach (self::DIAS as $dia) {
                        $valor = $censo->{'schedule_'.$dia};
                        if ($valor !== null) {
                            $horarios[$dia] = [$valor];
                        }
                    }
                }
                $leitura = $this->avaliar(
                    $horarios, $grade, $atual ? $turma->daily_hours : null,
                    $atual ? $turma->shift : null, $atual && $censo?->mediation !== null ? (int) $censo->mediation : null,
                    $atual && $censo?->alternance === true,
                );
                if (! $atual) {
                    // A grade tem versão; a permanência e a indicação
                    // legada não. Não atribuir o cadastro atual a outro corte.
                    $leitura['estado'] = 'desconhecido';
                    $leitura['integral_comprovado'] = null;
                    $leitura['pendencias'][] = ['codigo' => 'jornada_sem_vigencia_no_corte', 'dia' => null];
                }
            }
            $resultado[$turma->id] = [
                'escola' => $turma->school_id,
                'ano_letivo' => $ano->year,
                'corte' => $corte,
                'atributos_na_emissao' => today()->toDateString(),
                'versao_grade' => $versao?->version,
                'fonte' => $fonte,
                ...$leitura,
            ];
        }

        return $resultado;
    }

    /**
     * Avaliação pura dos dados de uma turma. Cada dia contém uma lista de
     * intervalos HH:MM-HH:MM. O cadastro atual fornece no máximo um;
     * a lista permite detectar sobreposição sem inventar horários adicionais.
     * Grade não é intervalo de relógio nem entra na soma de permanência.
     */
    public function avaliar(array $horarios, ?array $grade = null, ?string $horasDeclaradas = null,
        ?string $turno = null, ?int $mediacao = null, ?bool $alternancia = false, bool $fimDoDia = false): array
    {
        $divergencias = $pendencias = [];
        $dias = array_fill_keys(self::DIAS, null);
        $minutosGrade = $this->minutosDaGrade($grade, $divergencias);
        $informados = [];
        foreach ($horarios as $dia => $intervalos) {
            if (! in_array($dia, self::DIAS, true) || ! is_array($intervalos) || ! array_is_list($intervalos)) {
                throw new InvalidArgumentException('Formato de intervalos da jornada inválido.');
            }
            if ($intervalos !== []) {
                $informados[$dia] = true;
                $dias[$dia] = $this->minutosDoDia($intervalos, $dia, $divergencias, $fimDoDia);
            }
        }
        foreach (self::DIAS as $dia) {
            if (($minutosGrade[$dia] ?? 0) > 0) {
                $informados[$dia] = true;
                if (! array_key_exists($dia, $horarios) || $horarios[$dia] === []) {
                    $pendencias[] = ['codigo' => 'dia_com_aulas_sem_horario', 'dia' => $dia];
                } elseif ($dias[$dia] !== null && $minutosGrade[$dia] > $dias[$dia]) {
                    $divergencias[] = ['codigo' => 'grade_excede_horario', 'dia' => $dia];
                }
            }
        }

        $declarada = null;
        if ($horasDeclaradas !== null) {
            if (preg_match('/\A([0-9]{1,2})(?:\.([0-9]))?\z/', $horasDeclaradas, $partes) !== 1) {
                $divergencias[] = ['codigo' => 'jornada_legada_invalida', 'dia' => null];
            } else {
                $declarada = (int) $partes[1] * 60 + (int) ($partes[2] ?? 0) * 6;
                if ($declarada < 30 || $declarada > 960) {
                    $divergencias[] = ['codigo' => 'jornada_legada_invalida', 'dia' => null];
                    $declarada = null;
                }
            }
        }
        $porHoras = $declarada === null ? null : $declarada >= self::MINUTOS_INTEGRAL;
        $shift = $turno === null ? null : CensusReadiness::shift($turno);
        $porTurno = $shift === null ? null : $shift === 'integral';
        if ($porHoras !== null && $porTurno !== null && $porHoras !== $porTurno) {
            $divergencias[] = ['codigo' => 'indicacoes_legadas_divergentes', 'dia' => null];
        }
        $indicacao = $porHoras ?? $porTurno;

        $validos = array_filter($dias, fn (?int $n): bool => $n !== null);
        $completo = $informados !== [] && count($validos) === count($informados);
        $minutos = $validos === [] ? null : array_sum($validos);
        $integralPelosIntervalos = $completo ? min($validos) >= self::MINUTOS_INTEGRAL : null;
        if ($integralPelosIntervalos !== null
            && (($porHoras !== null && $porHoras !== $integralPelosIntervalos)
                || ($porTurno !== null && $porTurno !== $integralPelosIntervalos))) {
            $divergencias[] = ['codigo' => 'indicacao_legada_diverge_dos_horarios', 'dia' => null];
        }
        if ($horarios !== [] && $mediacao !== null && $mediacao !== 1) {
            $divergencias[] = ['codigo' => 'horario_com_mediacao_nao_presencial', 'dia' => null];
        }
        if ($mediacao !== 1) {
            $pendencias[] = ['codigo' => 'mediacao_presencial_nao_comprovada', 'dia' => null];
        }
        if ($alternancia) {
            $pendencias[] = ['codigo' => 'alternancia_sem_regra_de_jornada', 'dia' => null];
        } elseif ($alternancia === null) {
            $pendencias[] = ['codigo' => 'alternancia_nao_informada', 'dia' => null];
        }
        if ($validos === []) {
            $pendencias[] = ['codigo' => 'sem_horario_de_permanencia', 'dia' => null];
        }

        $estado = match (true) {
            $divergencias !== [] => 'divergente',
            $completo && $mediacao === 1 && $alternancia === false => 'comprovado',
            $validos === [] && ($indicacao !== null || array_sum($minutosGrade ?? []) > 0) => 'inferido',
            default => 'desconhecido',
        };

        return [
            'estado' => $estado,
            'integral_comprovado' => $estado === 'comprovado' ? $integralPelosIntervalos : null,
            'integral_indicado_legado' => $indicacao,
            'minutos_declarados_legado' => $declarada,
            'minutos_por_dia' => $dias,
            'minutos_dias_informados' => $minutos,
            'minutos_semana' => $completo && $alternancia === false ? $minutos : null,
            'dias_informados' => array_values(array_filter(self::DIAS, fn (string $dia): bool => isset($informados[$dia]))),
            'minutos_grade_por_dia' => $minutosGrade,
            'minutos_grade_semana' => $minutosGrade === null ? null : array_sum($minutosGrade),
            'divergencias' => $divergencias,
            'pendencias' => $pendencias,
            'uso_interno' => true,
            'rotulo' => 'Jornada ofertada cadastrada, não comprovação oficial nem frequência individual.',
        ];
    }

    private function minutosDoDia(array $intervalos, string $dia, array &$divergencias, bool $fimDoDia): ?int
    {
        $pares = [];
        foreach ($intervalos as $intervalo) {
            // Só o histórico de minutos da 000082 admite 1440 como fim;
            // o contrato HH:MM do cadastro legado permanece inalterado.
            $formato = $fimDoDia
                ? '/\A([01][0-9]|2[0-3]):([0-5][0-9])-([01][0-9]|2[0-4]):([0-5][0-9])\z/'
                : '/\A([01][0-9]|2[0-3]):([0-5][0-9])-([01][0-9]|2[0-3]):([0-5][0-9])\z/';
            if (! is_string($intervalo) || preg_match($formato, $intervalo, $p) !== 1
                || ((int) $p[3] === 24 && (int) $p[4] !== 0)) {
                $divergencias[] = ['codigo' => 'horario_invalido', 'dia' => $dia];

                return null;
            }
            $inicio = (int) $p[1] * 60 + (int) $p[2];
            $fim = (int) $p[3] * 60 + (int) $p[4];
            if ($fim <= $inicio) {
                $divergencias[] = ['codigo' => 'fim_nao_posterior_ao_inicio', 'dia' => $dia];

                return null;
            }
            $pares[] = [$inicio, $fim];
        }
        sort($pares);
        $fimAnterior = null;
        $total = 0;
        foreach ($pares as [$inicio, $fim]) {
            if ($fimAnterior !== null && $inicio < $fimAnterior) {
                $divergencias[] = ['codigo' => 'intervalos_sobrepostos', 'dia' => $dia];

                return null;
            }
            $total += $fim - $inicio;
            $fimAnterior = $fim;
        }

        return $total;
    }

    private function minutosDaGrade(?array $grade, array &$divergencias): ?array
    {
        if ($grade === null) {
            return null;
        }
        $duracao = $grade['lesson_minutes'] ?? null;
        $contagens = $grade['weekly_counts'] ?? null;
        if (! is_int($duracao) || $duracao < 1 || $duracao > 1440 || ! is_array($contagens) || $contagens === []) {
            $divergencias[] = ['codigo' => 'grade_invalida', 'dia' => null];

            return null;
        }
        $dias = array_fill_keys(self::DIAS, 0);
        foreach ($contagens as $quantidades) {
            if (! is_array($quantidades) || ! array_is_list($quantidades) || count($quantidades) !== 7) {
                $divergencias[] = ['codigo' => 'grade_invalida', 'dia' => null];

                return null;
            }
            foreach (self::DIAS as $i => $dia) {
                $n = $quantidades[$i];
                if (! is_int($n) || $n < 0 || $n > 24 || $dias[$dia] + $n * $duracao > 1440) {
                    $divergencias[] = ['codigo' => 'grade_invalida', 'dia' => $dia];

                    return null;
                }
                $dias[$dia] += $n * $duracao;
            }
        }

        return $dias;
    }
}
