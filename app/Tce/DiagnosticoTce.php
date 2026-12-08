<?php

namespace App\Tce;

use App\Academics\CensusAgeGradeUniverse;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Inventário de fontes e recortes internos, não resposta ou fiscalização oficial. */
final class DiagnosticoTce
{
    private const MINIMO_PROVISORIO = 200;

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
        $referencia = (int) config('censo.year_reference');
        $r = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'exercicio' => $ano->year, 'tipo_exercicio' => 'ano_letivo', 'corte' => $corte,
            'atributos_na_emissao' => today()->toDateString(),
            'estado_validacao' => 'provisorio_C04',
            'rotulo' => 'Inventário interno de evidências; não resposta, nota, remessa ou conformidade TCE-SP.',
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        if (! $disponivel || $escolas === []) {
            return $r;
        }

        $anoCenso = SchoolYear::query()->where('year', $referencia)->first(['id', 'year']);
        $r['recortes'] = [
            'painel_rede' => ['exercicio' => $ano->year, 'referencia' => 'status_atual_na_emissao',
                'motivo' => 'status_atual_nao_reconstitui_corte'],
            'relatorio_mensal' => ['exercicio' => $ano->year, 'competencia' => substr($corte, 0, 7),
                'referencia' => 'matriculas_ativas_na_emissao', 'motivo' => 'estoque_atual_distinto_de_movimentos_da_competencia'],
            'conferencia_censo' => ['exercicio' => $referencia,
                'referencia_etaria' => sprintf('%04d-03-31', $referencia),
                'referencia_censitaria' => CensusAgeGradeUniverse::dataReferenciaCenso($referencia)->toDateString(),
                'motivo' => $anoCenso === null ? 'ano_configurado_sem_cadastro' : ($referencia !== (int) $ano->year
                    ? 'exercicio_configurado_diverge_do_selecionado' : 'status_atual_e_referencia_censitaria_distintos_do_corte')],
            'equidade' => ['exercicio' => $ano->year, 'motivo' => 'ativos_e_concluidos_com_turma_atual_antes_da_protecao'],
            'hoje_na_escola' => ['motivo' => 'referencia_vigente_na_emissao_e_ultimo_dia_letivo_transcorrido'],
            'frequencia_mensal' => ['motivo' => 'competencia_e_turma_atual_com_fim_inclusivo_sem_cobertura_esperada'],
            'presenca' => ['motivo' => 'mes_do_exercicio_civil_com_alocacao_temporal_e_cobertura_propria'],
            'tempo_integral' => ['motivo' => 'subuniverso_jornada_pessoas_distintas_nao_comparavel_a_total_de_vinculos'],
            'alfabetizacao' => ['motivo' => 'subuniverso_serie_1_2_textual_nao_comparavel_a_total_de_vinculos'],
            'fila' => ['motivo' => 'pedido_ano_ingresso_nao_equivale_a_matricula'],
            'educacenso' => ['motivo' => 'referencia_oficial_e_universo_de_registros_distintos_do_corte'],
            'ano_civil' => ['motivo' => 'exercicio_civil_nao_equivale_ao_ano_letivo'],
        ];
        $rows = $this->agregados($escolas, $ano, $corte, $anoCenso?->id);
        foreach ($rows as $row) {
            $r['escolas'][$row->escola] = $this->escola($row, $anoCenso !== null && $referencia === (int) $ano->year);
        }
        $r['rede'] = $this->rede($r['escolas']);

        return $r;
    }

    /** Uma linha por escola, inclusive sem registros; nenhum dado individual sai do SQL. */
    private function agregados(array $escolas, SchoolYear $ano, string $corte, ?string $anoCenso): Collection
    {
        return collect(DB::connection('tenant')->select(<<<'SQL'
            WITH limites AS (
                SELECT CAST(? AS uuid) AS ano, CAST(? AS uuid) AS ano_censo,
                       CAST(? AS date) AS inicio, CAST(? AS date) AS fim, CAST(? AS date) AS corte
            ), escopo AS MATERIALIZED (
                SELECT s.id AS escola, s.status = 'active' AS ativa
                FROM schools s
                WHERE s.id IN (SELECT CAST(id AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS x(id))
                  AND s.deleted_at IS NULL
            ), vinculos AS MATERIALIZED (
                SELECT e.id, e.school_id, e.student_id, e.school_class_id, e.status, e.started_at, e.ended_at
                FROM student_enrollments e
                JOIN escopo u ON u.escola = e.school_id
                JOIN students p ON p.id = e.student_id AND p.deleted_at IS NULL
                CROSS JOIN limites l
                WHERE e.school_year_id = l.ano AND e.deleted_at IS NULL
            ), alocacoes AS MATERIALIZED (
                SELECT v.id AS vinculo, v.school_id, v.student_id, a.school_class_id AS turma,
                       a.class_type, a.class_inep_stage_code,
                       greatest(v.started_at, a.valid_from, l.inicio) AS inicio,
                       least(COALESCE(v.ended_at, l.corte + 1), COALESCE(a.valid_until, l.corte + 1), l.corte + 1) AS fim
                FROM vinculos v
                CROSS JOIN limites l
                JOIN enrollment_class_allocations a ON a.enrollment_id = v.id
                    AND a.school_id = v.school_id AND a.school_year_id = l.ano
                JOIN school_classes t ON t.id = a.school_class_id AND t.school_id = v.school_id
                    AND t.school_year_id = l.ano AND t.deleted_at IS NULL
                WHERE v.started_at IS NOT NULL AND (v.ended_at > v.started_at OR (v.ended_at IS NULL AND v.status = 'active'))
                  AND a.valid_from <= l.corte AND (a.valid_until IS NULL OR a.valid_until > l.inicio)
                  AND a.class_type IN (4, 5, 6, 9)
            ), no_corte AS (
                SELECT a.*, CASE WHEN a.class_type IN (6, 9) THEN EXISTS (
                    SELECT 1 FROM student_enrollments o
                    JOIN schools os ON os.id = o.school_id AND os.deleted_at IS NULL
                    WHERE o.student_id = a.student_id AND o.school_year_id = l.ano
                      AND o.id <> a.vinculo AND o.deleted_at IS NULL
                      AND (o.started_at IS NULL OR (o.started_at <= l.corte
                        AND (o.ended_at IS NULL OR o.ended_at > l.corte OR o.ended_at < o.started_at)))
                      AND NOT EXISTS (
                        SELECT 1 FROM enrollment_class_allocations oa
                        JOIN school_classes ot ON ot.id = oa.school_class_id AND ot.school_id = o.school_id
                          AND ot.school_year_id = o.school_year_id AND ot.deleted_at IS NULL
                        WHERE oa.enrollment_id = o.id AND oa.school_id = o.school_id
                          AND oa.school_year_id = l.ano AND oa.class_type IN (4, 5)
                          AND oa.valid_from <= l.corte AND (oa.valid_until IS NULL OR oa.valid_until > l.corte)
                          AND o.started_at IS NOT NULL
                          AND (o.ended_at > o.started_at OR (o.ended_at IS NULL AND o.status = 'active'))
                      )
                ) ELSE false END AS conflito
                FROM alocacoes a CROSS JOIN limites l
                WHERE a.inicio <= l.corte AND a.fim > l.corte
            ), matriculas AS (
                SELECT v.school_id AS escola, count(*) AS registros,
                       count(*) FILTER (WHERE v.status = 'active') AS ativos,
                       count(*) FILTER (WHERE v.started_at IS NULL OR (v.started_at <= l.corte
                         AND (v.ended_at IS NULL OR v.ended_at > l.corte OR v.ended_at < v.started_at))) AS candidatos,
                       count(*) FILTER (WHERE a.vinculo IS NOT NULL AND NOT a.conflito) AS comprovadas,
                       count(*) FILTER (WHERE a.class_type IN (6, 9) AND NOT a.conflito) AS curriculares,
                       count(*) FILTER (WHERE a.class_type IN (4, 5)) AS adicionais,
                       count(*) FILTER (WHERE a.conflito) AS conflitos,
                       count(*) FILTER (WHERE a.vinculo IS NOT NULL AND NOT a.conflito AND v.status <> 'active') AS corte_fora_ativos,
                       count(*) FILTER (WHERE v.status = 'active' AND (a.vinculo IS NULL OR a.conflito)) AS ativos_fora_corte,
                       count(*) FILTER (WHERE v.status = 'active' AND v.started_at > l.corte) AS ativos_inicio_posterior,
                       count(*) FILTER (WHERE v.status IN ('active', 'completed') AND EXISTS (
                           SELECT 1 FROM school_classes t JOIN escopo e ON e.escola = t.school_id
                           WHERE t.id = v.school_class_id AND e.ativa AND t.school_year_id = l.ano AND t.deleted_at IS NULL
                       )) AS equidade_bruta
                FROM vinculos v CROSS JOIN limites l
                LEFT JOIN no_corte a ON a.vinculo = v.id
                GROUP BY v.school_id
            ), censo AS (
                SELECT e.school_id AS escola, count(*) AS registros,
                       count(*) FILTER (WHERE e.status = 'active') AS ativos
                FROM student_enrollments e
                JOIN escopo u ON u.escola = e.school_id AND u.ativa
                JOIN students p ON p.id = e.student_id AND p.deleted_at IS NULL
                CROSS JOIN limites l
                WHERE e.school_year_id = l.ano_censo AND e.deleted_at IS NULL
                GROUP BY e.school_id
            ), calendario AS MATERIALIZED (
                SELECT u.escola, d.dia::date AS dia,
                       bool_or(COALESCE(c.kind IN ('holiday', 'recess', 'non_school_day'), false)) AS interrupcao,
                       bool_or(COALESCE(c.kind = 'extra_school_day', false)) AS extra,
                       count(c.id) > 0 AS explicito
                FROM escopo u CROSS JOIN limites l
                CROSS JOIN LATERAL generate_series(CAST(l.inicio AS timestamp), CAST(l.fim AS timestamp), interval '1 day') d(dia)
                LEFT JOIN school_calendar_days c ON c.school_year_id = l.ano AND c.date = d.dia::date
                    AND (c.school_id IS NULL OR c.school_id = u.escola)
                GROUP BY u.escola, d.dia
            ), dias AS (
                SELECT c.escola, count(*) FILTER (WHERE c.explicito) AS entradas_ano,
                       count(*) FILTER (WHERE c.explicito AND c.dia <= l.corte) AS entradas_corte,
                       count(*) FILTER (WHERE NOT c.interrupcao AND (EXTRACT(ISODOW FROM c.dia) <= 5 OR c.extra)) AS planejados,
                       count(*) FILTER (WHERE c.dia <= l.corte AND NOT c.interrupcao
                           AND (EXTRACT(ISODOW FROM c.dia) <= 5 OR c.extra)) AS ate_corte
                FROM calendario c CROSS JOIN limites l GROUP BY c.escola
            ), turmas_periodo AS MATERIALIZED (
                SELECT DISTINCT a.school_id AS escola, a.turma
                FROM alocacoes a WHERE a.class_type IN (6, 9) AND a.inicio < a.fim
            ), oferta_regular AS (
                SELECT a.school_id AS escola, count(DISTINCT a.turma) AS turmas
                FROM alocacoes a WHERE a.class_type IN (6, 9) AND a.inicio < a.fim
                    AND a.class_inep_stage_code IN (1, 2, 3, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 41, 56)
                GROUP BY a.school_id
            ), horarios AS (
                SELECT t.escola, t.turma,
                       ARRAY[NULLIF(btrim(c.schedule_monday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_tuesday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_wednesday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_thursday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_friday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_saturday), '') IS NOT NULL,
                             NULLIF(btrim(c.schedule_sunday), '') IS NOT NULL] AS semana
                FROM turmas_periodo t LEFT JOIN school_class_census c ON c.school_class_id = t.turma
            ), esperados AS MATERIALIZED (
                SELECT h.escola, h.turma, c.dia
                FROM horarios h JOIN calendario c ON c.escola = h.escola
                JOIN dias d ON d.escola = h.escola AND d.entradas_corte > 0
                CROSS JOIN limites l
                WHERE c.dia <= l.corte AND NOT c.interrupcao
                  AND (c.extra OR CASE WHEN true = ANY(h.semana)
                        THEN h.semana[CAST(EXTRACT(ISODOW FROM c.dia) AS integer)]
                        ELSE EXTRACT(ISODOW FROM c.dia) <= 5 END)
                  AND EXISTS (SELECT 1 FROM alocacoes a WHERE a.turma = h.turma AND a.school_id = h.escola
                      AND a.class_type IN (6, 9) AND a.inicio <= c.dia AND a.fim > c.dia)
            ), cobertura AS (
                SELECT e.escola, count(*) AS esperadas,
                       count(*) FILTER (WHERE s.id IS NOT NULL) AS com_chamada,
                       count(*) FILTER (WHERE s.id IS NULL) AS sem_chamada,
                       count(*) FILTER (WHERE s.id IS NOT NULL AND NOT EXISTS (
                           SELECT 1 FROM attendance_marks m WHERE m.attendance_session_id = s.id
                       )) AS sessao_vazia
                FROM esperados e LEFT JOIN attendance_sessions s ON s.school_class_id = e.turma AND s.attendance_date = e.dia
                GROUP BY e.escola
            ), turmas AS (
                SELECT h.escola, count(*) AS turmas_periodo,
                       count(*) FILTER (WHERE NOT (true = ANY(h.semana))) AS sem_horario
                FROM horarios h GROUP BY h.escola
            )
            SELECT u.escola, CAST(u.ativa AS integer) AS ativa,
                   COALESCE(m.registros, 0) AS registros, COALESCE(m.ativos, 0) AS ativos,
                   COALESCE(m.candidatos, 0) AS candidatos, COALESCE(m.comprovadas, 0) AS comprovadas,
                   COALESCE(m.curriculares, 0) AS curriculares, COALESCE(m.adicionais, 0) AS adicionais,
                   COALESCE(m.conflitos, 0) AS conflitos, COALESCE(m.corte_fora_ativos, 0) AS corte_fora_ativos,
                   COALESCE(m.ativos_fora_corte, 0) AS ativos_fora_corte,
                   COALESCE(m.ativos_inicio_posterior, 0) AS ativos_inicio_posterior,
                   COALESCE(m.equidade_bruta, 0) AS equidade_bruta,
                   COALESCE(c.registros, 0) AS censo_registros, COALESCE(c.ativos, 0) AS censo_ativos,
                   d.entradas_ano, d.entradas_corte, d.planejados, d.ate_corte,
                   COALESCE(t.turmas_periodo, 0) AS turmas_periodo, COALESCE(t.sem_horario, 0) AS sem_horario,
                   COALESCE(o.turmas, 0) AS turmas_regulares,
                   COALESCE(b.esperadas, 0) AS esperadas, COALESCE(b.com_chamada, 0) AS com_chamada,
                   COALESCE(b.sem_chamada, 0) AS sem_chamada, COALESCE(b.sessao_vazia, 0) AS sessao_vazia
            FROM escopo u
            LEFT JOIN matriculas m ON m.escola = u.escola
            LEFT JOIN censo c ON c.escola = u.escola
            JOIN dias d ON d.escola = u.escola
            LEFT JOIN turmas t ON t.escola = u.escola
            LEFT JOIN oferta_regular o ON o.escola = u.escola
            LEFT JOIN cobertura b ON b.escola = u.escola
            SQL, [$ano->id, $anoCenso, $ano->start_date->toDateString(), $ano->end_date->toDateString(), $corte,
            json_encode($escolas, JSON_THROW_ON_ERROR)]));
    }

    private function escola(object $v, bool $mesmoAnoCenso): array
    {
        $registros = (int) $v->registros;
        $candidatos = (int) $v->candidatos;
        $comprovadas = (int) $v->comprovadas;
        $incertas = $candidatos - $comprovadas;
        $base = $registros > 0 && ($incertas === 0 || $comprovadas > 0) ? $comprovadas : null;
        $ativa = (int) $v->ativa === 1;
        $ativos = $ativa && $registros > 0 ? (int) $v->ativos : null;
        $censo = $ativa && (int) $v->censo_registros > 0 ? (int) $v->censo_ativos : null;
        $equidade = $ativa && $registros > 0 ? (int) $v->equidade_bruta : null;
        $motivos = [];
        if ($registros === 0) {
            $motivos['sem_registros_de_matricula_no_ano'] = 1;
        }
        if ($incertas > 0) {
            $motivos['alocacao_ou_janela_indeterminada'] = $incertas;
        }
        if ((int) $v->conflitos > 0) {
            $motivos['conflito_de_vinculos'] = (int) $v->conflitos;
        }
        if ((int) $v->ativos_inicio_posterior > 0) {
            $motivos['matricula_ativa_com_inicio_posterior_ao_corte'] = (int) $v->ativos_inicio_posterior;
        }
        if ((int) $v->ativos_fora_corte > 0 || (int) $v->corte_fora_ativos > 0) {
            $motivos['composicao_ativos_diverge_do_corte'] = 1;
        }
        $entradasAno = (int) $v->entradas_ano;
        $entradasCorte = (int) $v->entradas_corte;
        $turmas = (int) $v->turmas_periodo;
        $planejados = $entradasAno > 0 ? (int) $v->planejados : null;
        $ateCorte = $entradasCorte > 0 ? (int) $v->ate_corte : null;
        $calendario = [];
        if ($entradasAno === 0) {
            $calendario['calendario_anual_sem_registro_explicito'] = 1;
        }
        if ($entradasCorte === 0) {
            $calendario['calendario_ate_corte_sem_registro_explicito'] = 1;
        }
        $minimo = (int) $v->turmas_regulares > 0 ? self::MINIMO_PROVISORIO : null;
        if ($minimo === null) {
            $calendario['aplicabilidade_minimo_nao_comprovada'] = 1;
        }
        $diferenca = $minimo !== null && $planejados !== null ? max(0, $minimo - $planejados) : null;
        if ($diferenca > 0) {
            $calendario['planejamento_anual_abaixo_referencia_provisoria'] = 1;
        }
        $cobertura = [];
        $esperadas = $entradasCorte > 0 && $turmas > 0 ? (int) $v->esperadas : null;
        $semChamada = $esperadas === null ? null : (int) $v->sem_chamada;
        $vazias = $esperadas === null ? null : (int) $v->sessao_vazia;
        if ($turmas === 0) {
            $cobertura['sem_turma_com_alocacao_curricular_comprovada_no_periodo'] = 1;
        } else {
            $cobertura['vigencia_do_horario_nao_comprovada'] = $turmas;
        }
        if ($entradasCorte === 0 && $turmas > 0) {
            $cobertura['turmas_sem_calendario_explicito'] = $turmas;
        }
        if ((int) $v->sem_horario > 0) {
            $cobertura['turmas_sem_horario_explicito'] = (int) $v->sem_horario;
        }
        if ($semChamada > 0) {
            $cobertura['turma_dia_letivo_sem_chamada'] = $semChamada;
        }
        if ($vazias > 0) {
            $cobertura['sessao_sem_marca'] = $vazias;
        }

        return [
            'matriculas' => [
                'registros_no_ano' => $registros > 0 ? $registros : null,
                'candidatos_no_corte' => $registros > 0 ? $candidatos : null,
                'comprovadas_no_corte' => $base,
                'curriculares' => $base === null ? null : (int) $v->curriculares,
                'adicionais' => $base === null ? null : (int) $v->adicionais,
                'indeterminadas' => $registros > 0 ? $incertas : null,
                'pendencias' => $motivos,
            ],
            'consumidores' => [
                'painel_rede' => $this->comparar($base, $ativos, $ativa, true, 'status_atual_nao_reconstitui_corte'),
                'relatorio_mensal' => $this->comparar($base, $ativos, $ativa, true, 'estoque_atual_nao_e_movimento_da_competencia'),
                'conferencia_censo' => $this->comparar($base, $censo, $ativa, $mesmoAnoCenso, 'referencia_censitaria_distinta_do_corte'),
                'equidade_universo_bruto' => $this->comparar($base, $equidade, $ativa, true, 'ativos_e_concluidos_com_turma_atual_antes_da_protecao'),
            ],
            'calendario' => [
                'dias_planejados_ano' => $planejados, 'dias_planejados_ate_corte' => $ateCorte,
                'minimo_anual_provisorio' => $minimo, 'dias_abaixo_referencia' => $diferenca,
                'pendencias' => $calendario,
            ],
            'cobertura' => [
                'turmas_com_alocacao_no_periodo' => $turmas > 0 ? $turmas : null,
                'turmas_sem_calendario_explicito' => $turmas > 0 ? ($entradasCorte === 0 ? $turmas : 0) : null,
                'turmas_dia_esperadas' => $esperadas,
                'turmas_dia_com_chamada' => $esperadas === null ? null : (int) $v->com_chamada,
                'turmas_dia_sem_chamada' => $semChamada, 'sessoes_sem_marca' => $vazias,
                'pendencias' => $cobertura,
            ],
        ];
    }

    private function comparar(?int $base, ?int $valor, bool $ativa, bool $mesmoAno, string $recorte): array
    {
        $diferenca = $base !== null && $valor !== null && $mesmoAno ? $valor - $base : null;

        return [
            'contagem_na_emissao' => $valor, 'diferenca_para_corte' => $diferenca,
            'motivo' => ! $ativa ? 'escola_fora_do_escopo_ativo_do_consumidor' : (! $mesmoAno
                ? 'exercicio_do_consumidor_distinto_ou_indisponivel' : ($valor === null || $base === null
                    ? 'base_de_comparacao_nao_comprovada' : ($diferenca !== 0 ? 'divergencia_de_contagem' : $recorte))),
            'regra_de_recorte' => $recorte,
        ];
    }

    /** Não imputar parcela indisponível como zero nem compensar divergências de escolas. */
    private function rede(array $escolas): array
    {
        $rede = [];
        foreach (['matriculas', 'calendario', 'cobertura'] as $grupo) {
            $rede[$grupo] = ['pendencias' => []];
            foreach ($escolas as $u) {
                foreach ($u[$grupo] as $chave => $valor) {
                    if ($chave === 'pendencias') {
                        foreach ($valor as $motivo => $n) {
                            $rede[$grupo]['pendencias'][$motivo] = ($rede[$grupo]['pendencias'][$motivo] ?? 0) + $n;
                        }

                        continue;
                    }
                    if ($grupo === 'calendario' && $chave === 'minimo_anual_provisorio') {
                        continue;
                    }
                    if (! array_key_exists($chave, $rede[$grupo])) {
                        $rede[$grupo][$chave] = 0;
                    }
                    $rede[$grupo][$chave] = $valor === null || $rede[$grupo][$chave] === null
                        ? null : $rede[$grupo][$chave] + $valor;
                }
            }
        }
        $rede['calendario']['unidade'] = 'escola_dias';
        $rede['calendario']['minimo_anual_provisorio_por_escola'] = self::MINIMO_PROVISORIO;
        foreach ($escolas as $u) {
            foreach ($u['consumidores'] as $nome => $c) {
                $rede['consumidores'][$nome] ??= [
                    'contagem_na_emissao' => 0, 'diferenca_para_corte' => 0,
                    'escolas_com_divergencia' => 0, 'escolas_sem_comparacao' => 0, 'pendencias' => [],
                ];
                $a = &$rede['consumidores'][$nome];
                foreach (['contagem_na_emissao', 'diferenca_para_corte'] as $campo) {
                    $a[$campo] = $a[$campo] === null || $c[$campo] === null ? null : $a[$campo] + $c[$campo];
                }
                $a['escolas_sem_comparacao'] += $c['diferenca_para_corte'] === null ? 1 : 0;
                $a['escolas_com_divergencia'] += $c['diferenca_para_corte'] !== null && $c['diferenca_para_corte'] !== 0 ? 1 : 0;
                $a['pendencias'][$c['motivo']] = ($a['pendencias'][$c['motivo']] ?? 0) + 1;
                unset($a);
            }
        }

        return $rede;
    }
}
