<?php

namespace App\BuscaAtiva;

use App\Academics\EnrollmentAllocationHistory;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\AttendanceAlertPolicy;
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

/** Diagnóstico comparativo interno, não motor de alerta ou gatilho jurídico. */
final class DiagnosticoBuscaAtiva
{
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
            throw new LogicException('O diagnóstico exige transação própria somente leitura.');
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
        $disponivel = $ano->status !== 'planned' && $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString()
            && $corte <= today()->toDateString();
        $r = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'ano_letivo' => $ano->year, 'corte' => $corte,
            'atributos_na_emissao' => today()->toDateString(), 'disponivel' => $disponivel,
            'motivo' => $disponivel ? null : 'corte_indisponivel',
            'estado_regra_juridica' => 'provisorio_B04',
            'rotulo' => 'Diagnóstico provisório de triagens na emissão, não frequência oficial, gatilho jurídico ou ausência de risco.',
            'escolas' => [], 'rede' => null,
        ];
        if (! $disponivel || $escolas === []) {
            return $r;
        }

        $unidades = array_fill_keys($escolas, $this->vazio());
        $elegiveis = [];
        foreach ($this->vinculos($escolas, $ano, $corte) as $v) {
            $u = &$unidades[$v->escola];
            $motivo = match (true) {
                ! $this->janelaComprovada($v), $v->turma_comprovada === null => 'alocacao_ou_janela_nao_comprovada',
                in_array((int) $v->class_type, [4, 5], true) => 'atividade_adicional',
                (int) $v->conflito === 1 => 'conflito_de_vinculos',
                ! in_array((int) $v->class_type, [6, 9], true) => 'tipo_curricular_nao_comprovado',
                default => null,
            };
            if ($motivo !== null) {
                if ($motivo === 'atividade_adicional') {
                    $u['cobertura']['fora_escopo']++;
                } else {
                    $u['cobertura']['universo_indeterminado']++;
                    $this->pendencia($u['cobertura'], $motivo);
                }
                unset($u);

                continue;
            }
            $u['cobertura']['elegiveis']++;
            $elegiveis[$v->vinculo] = $v;
            unset($u);
        }

        // Parâmetros na emissão, sem fingir vigência histórica. Reutilizar
        // o serviço de políticas e os defaults do consumidor atual.
        $parametros = app(ActiveSearchAlerts::class)->parameters($ano);
        $politicas = app(AttendanceAlertPolicy::class)->versions($ano, $parametros);
        $mapa = [];
        foreach ($elegiveis as $v) {
            $mapa[] = [
                'vinculo' => $v->vinculo, 'escola' => $v->escola, 'pessoa' => $v->pessoa,
                'turma' => $v->turma_comprovada, 'inicio' => $v->started_at,
                'modalidade' => $this->modalidade($v),
            ];
        }
        $marcas = $this->marcas($ano, $corte, $mapa);
        foreach ($elegiveis as $v) {
            $u = &$unidades[$v->escola];
            $agregado = $marcas->get($v->vinculo);
            if ($agregado === null) {
                throw new LogicException('Agregado de marcas indisponível para vínculo elegível.');
            }
            if ((int) $agregado->calendario_explicito === 0) {
                $this->pendencia($u['cobertura'], 'calendario_sem_registro_explicito');
            }
            $modalidade = $agregado->modalidade;
            if ($modalidade === 'other') {
                $this->pendencia($u['cobertura'], 'modalidade_nao_comprovada');
            }
            [$legado, $atual, $motivos] = $this->triagens($agregado, $politicas->get($modalidade), $modalidade);
            foreach ($motivos as $motivo) {
                $this->pendencia($u['cobertura'], $motivo);
            }
            if ($legado === null || $atual === null) {
                $u['cobertura']['sem_triagem_comparavel']++;
                $u['triagens']['indeterminadas']++;
            } else {
                $u['cobertura']['com_triagem_comparavel']++;
                $campo = match (true) {
                    $legado && $atual => 'ambas_sinalizam',
                    $legado => 'somente_legada',
                    $atual => 'somente_atual',
                    default => 'nenhuma_sinaliza_nas_marcas',
                };
                $u['triagens'][$campo]++;
                if ($legado !== $atual) {
                    $u['triagens']['divergentes']++;
                    $this->pendencia($u['triagens'], $legado ? 'criterio_legado_exclusivo' : 'criterio_atual_exclusivo');
                }
            }
            unset($u);
        }

        foreach ($this->casos($ano, $corte, $escolas) as $caso) {
            $u = &$unidades[$caso->escola]['titularidade'];
            $aberto = $this->dia($caso->opened_at);
            if ($aberto !== null && $aberto > $corte) {
                unset($u);

                continue;
            }
            $alterado = $this->dia($caso->updated_at);
            if ($aberto === null || $alterado === null || $alterado > $corte || $alterado < $aberto) {
                $u['estado_indeterminado']++;
                $this->pendencia($u, 'estado_do_caso_no_corte_nao_comprovado');
                unset($u);

                continue;
            }
            if (in_array($caso->status, ['open', 'referred'], true)) {
                $u['abertos_ou_encaminhados']++;
                $vigente = $elegiveis[$caso->vinculo] ?? null;
                $motivo = match (true) {
                    (int) $caso->escopo_coerente !== 1 => 'escopo_do_caso_divergente',
                    $vigente !== null && $vigente->escola === $caso->escola && $vigente->pessoa === $caso->pessoa => null,
                    (int) $caso->outro_vigente === 1 => 'outro_vinculo_vigente_no_corte',
                    default => 'titularidade_no_corte_nao_comprovada',
                };
                if ($motivo === null) {
                    $u['titularidade_comprovada']++;
                } else {
                    $u['pendentes']++;
                    $this->pendencia($u, $motivo);
                }
            }
            unset($u);
        }

        foreach ($this->documentos($ano, $escolas) as $doc) {
            $u = &$unidades[$doc->escola]['documentos'];
            $emissao = $this->dia($doc->issued_at);
            if ($emissao !== null && $emissao > $corte) {
                unset($u);

                continue;
            }
            if ($emissao === null || (int) $doc->escopo_coerente !== 1) {
                $u['indeterminados']++;
                $this->pendencia($u, 'emissao_ou_escopo_nao_comprovado');
                unset($u);

                continue;
            }
            if ($doc->revoked_at !== null && $this->dia($doc->revoked_at) <= $corte) {
                $u['revogados']++;
                unset($u);

                continue;
            }
            $u['emitidos_nao_revogados']++;
            if ($doc->legal_trigger_key !== 'ldb_12_viii') {
                $u['sem_trilha_de_entrega']++;
                $this->pendencia($u, 'eca_sem_trilha_de_entrega_no_legado');
            } elseif ($doc->sent_on === null || $doc->sent_on > $corte || (int) $doc->tem_autor_envio !== 1) {
                $u['sem_envio_registrado']++;
                $this->pendencia($u, 'envio_nao_comprovado_no_corte');
            } elseif ($doc->received_on === null || $doc->received_on > $corte || (int) $doc->tem_recibo !== 1) {
                $u['sem_recibo_registrado']++;
                $this->pendencia($u, 'recibo_nao_comprovado_no_corte');
            } else {
                $u['com_recibo_registrado']++;
            }
            unset($u);
        }

        $rede = $this->vazio();
        foreach ($unidades as $id => $u) {
            $r['escolas'][$id] = $this->finalizar($u);
            foreach ($u as $grupo => $contagens) {
                foreach ($contagens as $chave => $n) {
                    if ($chave === 'pendencias') {
                        foreach ($n as $motivo => $quantidade) {
                            $rede[$grupo][$chave][$motivo] = ($rede[$grupo][$chave][$motivo] ?? 0) + $quantidade;
                        }
                    } else {
                        $rede[$grupo][$chave] += $n;
                    }
                }
            }
        }
        $r['rede'] = $this->finalizar($rede);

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

    private function modalidade(object $v): string
    {
        $turma = $v->class_inep_stage_code === null ? null : (int) $v->class_inep_stage_code;
        $individual = $v->inep_stage_code === null ? null : (int) $v->inep_stage_code;
        $permitidas = match ($turma) {
            3 => [1, 2],
            22, 23 => [14, 15, 16, 17, 18, 19, 20, 21, 41],
            56 => [1, 2, 14, 15, 16, 17, 18, 19, 20, 21, 41],
            72 => [69, 70, 72],
            default => [$turma],
        };
        if ($turma === null || ($individual === null && in_array($turma, [3, 22, 23, 56], true))
            || ($individual !== null && ! in_array($individual, $permitidas, true))) {
            return 'other';
        }

        return AttendanceAlertPolicy::modality($individual ?? $turma);
    }

    /**
     * Uma linha por vínculo elegível, inclusive sem nenhuma marca.
     * O mapa contém apenas as chaves transitórias e os atributos mínimos
     * do #407; calendário e marcas são agregados no banco, não no PHP.
     */
    private function marcas(SchoolYear $ano, string $corte, array $mapa): Collection
    {
        $inicioAno = $ano->start_date->toDateString();
        $inicioMes = max($inicioAno, substr($corte, 0, 7).'-01');
        $rows = DB::connection('tenant')->select(<<<'SQL'
            WITH mapa AS MATERIALIZED (
                SELECT vinculo, escola, pessoa, turma, inicio, modalidade
                FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS x(vinculo uuid, escola uuid, pessoa uuid, turma uuid, inicio date, modalidade text)
            ), limites AS (
                SELECT CAST(? AS uuid) AS ano, CAST(? AS date) AS inicio_ano,
                       CAST(? AS date) AS corte, CAST(? AS date) AS inicio_mes
            ), escolas AS (
                SELECT DISTINCT escola FROM mapa
            ), calendario AS MATERIALIZED (
                SELECT c.school_id, c.date AS dia,
                       bool_or(c.kind IN ('holiday', 'recess', 'non_school_day')) AS interrupcao,
                       bool_or(c.kind = 'extra_school_day') AS extra
                FROM school_calendar_days c
                CROSS JOIN limites l
                WHERE c.school_year_id = l.ano AND c.date <= l.corte
                  AND (c.school_id IS NULL OR c.school_id IN (SELECT escola FROM escolas))
                GROUP BY c.school_id, c.date
            ), escolas_calendario AS (
                SELECT e.escola, CAST(EXISTS (
                    SELECT 1 FROM calendario c
                    WHERE c.school_id IS NULL OR c.school_id = e.escola
                ) AS integer) AS explicito
                FROM escolas e
            ), dias_letivos AS MATERIALIZED (
                SELECT e.escola, g.dia::date AS dia
                FROM escolas e
                CROSS JOIN limites l
                CROSS JOIN LATERAL generate_series(
                    CAST(l.inicio_ano AS timestamp), CAST(l.corte AS timestamp), interval '1 day'
                ) AS g(dia)
                LEFT JOIN calendario r ON r.school_id IS NULL AND r.dia = g.dia::date
                LEFT JOIN calendario u ON u.school_id = e.escola AND u.dia = g.dia::date
                WHERE NOT (COALESCE(r.interrupcao, false) OR COALESCE(u.interrupcao, false))
                  AND (EXTRACT(ISODOW FROM g.dia) <= 5
                       OR COALESCE(r.extra, false) OR COALESCE(u.extra, false))
            ), esperados AS (
                SELECT v.vinculo, count(d.dia) AS dias
                FROM mapa v
                LEFT JOIN dias_letivos d ON d.escola = v.escola AND d.dia >= v.inicio
                GROUP BY v.vinculo
            ), marcas_escola AS MATERIALIZED (
                -- O legado lê todas as turmas da escola no ano, inclusive
                -- marcas anteriores ao início do vínculo e dias não letivos.
                -- Não acrescentar filtro de turma atual ou de exclusão aqui.
                SELECT v.vinculo, s.attendance_date AS dia, m.status,
                       t.id AS turma, v.turma AS turma_comprovada, v.inicio
                FROM mapa v
                JOIN school_classes t ON t.school_id = v.escola
                JOIN attendance_sessions s ON s.school_class_id = t.id
                JOIN attendance_marks m ON m.attendance_session_id = s.id AND m.student_id = v.pessoa
                CROSS JOIN limites l
                WHERE t.school_year_id = l.ano AND s.attendance_date BETWEEN l.inicio_ano AND l.corte
            ), legado_janela AS (
                SELECT vinculo, dia, status,
                       max(dia) FILTER (WHERE status IN ('present', 'justified'))
                           OVER (PARTITION BY vinculo) AS ultima_nao_falta
                FROM marcas_escola
            ), legado AS (
                SELECT j.vinculo,
                       count(*) FILTER (WHERE j.status = 'absent'
                           AND (j.ultima_nao_falta IS NULL OR j.dia > j.ultima_nao_falta)) AS sequencia,
                       count(*) FILTER (WHERE j.status = 'present') AS p_ano,
                       count(*) FILTER (WHERE j.status IN ('present', 'absent')) AS pf_ano,
                       count(*) FILTER (WHERE j.status = 'present' AND j.dia >= l.inicio_mes) AS p_mes,
                       count(*) FILTER (WHERE j.status IN ('present', 'absent') AND j.dia >= l.inicio_mes) AS pf_mes,
                       count(*) FILTER (WHERE j.status IS NULL
                           OR j.status NOT IN ('present', 'absent', 'justified')) AS desconhecidas
                FROM legado_janela j
                CROSS JOIN limites l
                GROUP BY j.vinculo
            ), atual_por_dia AS MATERIALIZED (
                -- A concorrência é examinada mesmo em dias não letivos,
                -- como no diagnóstico anterior.
                SELECT vinculo, dia, count(*) AS quantidade, min(status) AS status
                FROM marcas_escola
                WHERE turma = turma_comprovada AND dia >= inicio
                  AND status IN ('present', 'absent', 'justified')
                GROUP BY vinculo, dia
            ), concorrentes AS (
                SELECT vinculo, count(*) FILTER (WHERE quantidade <> 1) AS dias
                FROM atual_por_dia
                GROUP BY vinculo
            ), atual_janela AS (
                -- Somente marcas válidas nos dias esperados. Dias sem marca
                -- não entram na janela; P e J interrompem a sequência.
                SELECT a.vinculo, a.dia, a.status,
                       max(a.dia) FILTER (WHERE a.status IN ('present', 'justified'))
                           OVER (PARTITION BY a.vinculo) AS ultima_nao_falta
                FROM atual_por_dia a
                JOIN mapa v ON v.vinculo = a.vinculo
                JOIN dias_letivos d ON d.escola = v.escola AND d.dia = a.dia
                WHERE a.quantidade = 1
            ), atual AS (
                SELECT j.vinculo,
                       count(*) FILTER (WHERE j.status = 'absent'
                           AND (j.ultima_nao_falta IS NULL OR j.dia > j.ultima_nao_falta)) AS sequencia,
                       count(*) AS dias_com_marca,
                       count(*) FILTER (WHERE j.status = 'present' AND j.dia >= l.inicio_mes) AS p_mes,
                       count(*) FILTER (WHERE j.dia >= l.inicio_mes) AS pfj_mes
                FROM atual_janela j
                CROSS JOIN limites l
                GROUP BY j.vinculo
            )
            SELECT v.vinculo, v.modalidade, c.explicito AS calendario_explicito,
                   COALESCE(l.sequencia, 0) AS legado_sequencia,
                   COALESCE(l.p_ano, 0) AS legado_p_ano, COALESCE(l.pf_ano, 0) AS legado_pf_ano,
                   COALESCE(l.p_mes, 0) AS legado_p_mes, COALESCE(l.pf_mes, 0) AS legado_pf_mes,
                   COALESCE(l.desconhecidas, 0) AS marcas_nao_reconhecidas,
                   COALESCE(a.sequencia, 0) AS atual_sequencia,
                   COALESCE(a.p_mes, 0) AS atual_p_mes, COALESCE(a.pfj_mes, 0) AS atual_pfj_mes,
                   COALESCE(e.dias, 0) AS dias_esperados, COALESCE(a.dias_com_marca, 0) AS dias_com_marca,
                   COALESCE(k.dias, 0) AS dias_com_marcas_concorrentes
            FROM mapa v
            JOIN escolas_calendario c ON c.escola = v.escola
            LEFT JOIN legado l ON l.vinculo = v.vinculo
            LEFT JOIN atual a ON a.vinculo = v.vinculo
            LEFT JOIN esperados e ON e.vinculo = v.vinculo
            LEFT JOIN concorrentes k ON k.vinculo = v.vinculo
            SQL, [json_encode($mapa, JSON_THROW_ON_ERROR), $ano->id, $inicioAno, $corte, $inicioMes]);

        return collect($rows)->keyBy('vinculo');
    }

    /** Comparação das regras existentes, não frequência temporal oficial. */
    private function triagens(object $m, array $politica, string $modalidade): array
    {
        $motivos = [];
        $desconhecidas = (int) $m->marcas_nao_reconhecidas;
        if ($desconhecidas > 0) {
            $motivos[] = 'marca_nao_reconhecida';
        }
        $anoLegado = (int) $m->legado_pf_ano;
        $mesLegado = (int) $m->legado_pf_mes;
        $legado = $anoLegado === 0 ? null : ((int) $m->legado_sequencia >= 3
            || ($mesLegado > 0 && round(100 * (int) $m->legado_p_mes / $mesLegado) < 75)
            || round(100 * (int) $m->legado_p_ano / $anoLegado) < 75);
        if ($legado === null) {
            $motivos[] = 'triagem_legada_sem_denominador';
        }

        $atual = null;
        if ((int) $m->dias_com_marcas_concorrentes > 0) {
            $motivos[] = 'marcas_concorrentes_na_turma';
        } elseif ($modalidade !== 'other' && $desconhecidas === 0) {
            $total = (int) $m->dias_com_marca;
            $totalMes = (int) $m->atual_pfj_mes;
            if ($total > 0) {
                $atual = (int) $m->atual_sequencia >= $politica['days']
                    || ($totalMes > 0 && 100 * (int) $m->atual_p_mes < $politica['percentage'] * $totalMes);
            }
            if ($total < (int) $m->dias_esperados) {
                $motivos[] = 'dias_sem_marca_na_triagem_atual';
            }
            if ($totalMes === 0) {
                $motivos[] = 'triagem_atual_sem_marcas_no_mes';
            }
        }
        if ($atual === null) {
            $motivos[] = 'triagem_atual_nao_comprovada';
        }

        return [$legado, $atual, $motivos];
    }

    private function casos(SchoolYear $ano, string $corte, array $escolas): Collection
    {
        // Apenas casos da origem autorizada. O outro vínculo, inclusive
        // externo ao escopo, é somente um booleano de existência.
        return DB::connection('tenant')->table('active_search_cases as c')
            ->join('student_enrollments as e', 'e.id', '=', 'c.enrollment_id')
            ->where('c.school_year_id', $ano->id)->whereIn('c.school_id', $escolas)
            ->select('c.school_id as escola', 'c.enrollment_id as vinculo', 'c.student_id as pessoa',
                'c.status', 'c.opened_at', 'c.updated_at')
            ->selectRaw('CAST(e.school_id = c.school_id AND e.student_id = c.student_id AND e.school_year_id = c.school_year_id AS integer) AS escopo_coerente')
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM student_enrollments v
                    JOIN students p ON p.id = v.student_id AND p.deleted_at IS NULL
                    JOIN schools s ON s.id = v.school_id AND s.deleted_at IS NULL
                    JOIN enrollment_class_allocations a ON a.enrollment_id = v.id
                      AND a.school_id = v.school_id AND a.school_year_id = v.school_year_id
                    JOIN school_classes t ON t.id = a.school_class_id AND t.school_id = v.school_id
                      AND t.school_year_id = v.school_year_id AND t.deleted_at IS NULL
                    WHERE v.student_id = c.student_id AND v.school_year_id = c.school_year_id
                      AND v.id <> c.enrollment_id AND v.deleted_at IS NULL
                      AND v.started_at <= ?
                      AND ((v.ended_at IS NULL AND v.status = 'active') OR v.ended_at > ?)
                      AND (v.ended_at IS NULL OR v.ended_at > v.started_at)
                      AND a.valid_from <= ? AND (a.valid_until IS NULL OR a.valid_until > ?)
                      AND a.class_type IN (6, 9)
                ) AS integer) AS outro_vigente
                SQL, [$corte, $corte, $corte, $corte])
            ->get();
    }

    private function documentos(SchoolYear $ano, array $escolas): Collection
    {
        return DB::connection('tenant')->table('issued_documents as d')
            ->join('active_search_cases as c', 'c.id', '=', 'd.active_search_case_id')
            ->where('d.kind', 'active_search_referral')->whereIn('d.school_id', $escolas)
            ->where(fn (Builder $q) => $q->where('d.snapshot_school_year', $ano->year)->orWhere('c.school_year_id', $ano->id))
            ->select('d.school_id as escola', 'd.issued_at', 'd.revoked_at', 'd.legal_trigger_key', 'd.sent_on', 'd.received_on')
            ->selectRaw('CAST(d.school_id = c.school_id AND d.student_id = c.student_id AND d.enrollment_id = c.enrollment_id AND d.snapshot_school_year = ? AND c.school_year_id = ? AS integer) AS escopo_coerente', [$ano->year, $ano->id])
            ->selectRaw('CAST(d.sent_by IS NOT NULL AS integer) AS tem_autor_envio')
            ->selectRaw('CAST(d.received_by IS NOT NULL AND d.receipt_protocol IS NOT NULL AS integer) AS tem_recibo')
            ->get();
    }

    private function dia(?string $timestamp): ?string
    {
        return $timestamp === null ? null : Carbon::parse($timestamp)->setTimezone(config('app.timezone'))->toDateString();
    }

    private function vazio(): array
    {
        return [
            'cobertura' => ['elegiveis' => 0, 'com_triagem_comparavel' => 0, 'sem_triagem_comparavel' => 0,
                'universo_indeterminado' => 0, 'fora_escopo' => 0, 'pendencias' => []],
            'triagens' => ['ambas_sinalizam' => 0, 'somente_legada' => 0, 'somente_atual' => 0,
                'nenhuma_sinaliza_nas_marcas' => 0, 'divergentes' => 0, 'indeterminadas' => 0, 'pendencias' => []],
            'titularidade' => ['abertos_ou_encaminhados' => 0, 'titularidade_comprovada' => 0,
                'pendentes' => 0, 'estado_indeterminado' => 0, 'pendencias' => []],
            'documentos' => ['emitidos_nao_revogados' => 0, 'revogados' => 0, 'indeterminados' => 0,
                'sem_envio_registrado' => 0, 'sem_recibo_registrado' => 0, 'sem_trilha_de_entrega' => 0,
                'com_recibo_registrado' => 0, 'pendencias' => []],
        ];
    }

    private function pendencia(array &$grupo, string $motivo): void
    {
        $grupo['pendencias'][$motivo] = ($grupo['pendencias'][$motivo] ?? 0) + 1;
    }

    private function finalizar(array $u): array
    {
        $n = $u['cobertura']['elegiveis'];
        $com = $u['cobertura']['com_triagem_comparavel'];
        $u['cobertura']['cobertura_pct'] = $n > 0 ? round(100 * $com / $n, 1) : null;
        if ($com === 0) {
            foreach (['ambas_sinalizam', 'somente_legada', 'somente_atual', 'nenhuma_sinaliza_nas_marcas', 'divergentes'] as $campo) {
                $u['triagens'][$campo] = null;
            }
            $u['triagens']['motivo'] = 'sem_triagens_comparaveis';
        } else {
            $u['triagens']['motivo'] = null;
        }

        return $u;
    }
}
