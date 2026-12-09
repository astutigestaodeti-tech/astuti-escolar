<?php

namespace App\AlimentacaoEscolar;

use App\Academics\AdditionalParticipationService;
use App\Academics\EnrollmentAllocationHistory;
use App\Attendance\CoberturaMensalPresenca;
use App\Attendance\ProjecaoTemporalPresenca;
use App\Census\CensusReadiness;
use App\Meals\SchoolMeals;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\TempoIntegral\JornadaDaTurma;
use Carbon\CarbonImmutable;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Diagnóstico interno de fontes, não cálculo nutricional, financeiro ou de consumo. */
final class DiagnosticoAlimentacao
{
    private const INICIAIS = [14, 15, 16, 17, 18];

    private const FINAIS = [19, 20, 21, 41];

    private const EJA = [69, 70, 72];

    public function __construct(private readonly JornadaDaTurma $jornada) {}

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

    /**
     * Fonte operacional interna: somente escola previamente autorizada e
     * classificação curricular já usada pelo diagnóstico. Não chama legado.
     * AEE exige a fonte de participação adicional de N04.
     */
    public function alunosEsperadosNoCorte(string $escola, SchoolYear $ano, int $categoria, string $corte): array
    {
        $etapa = [1 => 'creche', 2 => 'pre_escola', 3 => 'fundamental_iniciais', 4 => 'fundamental_finais', 5 => 'eja'][$categoria] ?? null;
        $resultado = ['quantidade' => null, 'fonte' => 'diagnostico_alimentacao_titularidade', 'motivo' => 'fonte_indisponivel'];
        if ($etapa === null || $ano->status === 'planned' || $ano->start_date === null || $ano->end_date === null
            || $corte < $ano->start_date->toDateString() || $corte > $ano->end_date->toDateString()
            || $corte > today('America/Sao_Paulo')->toDateString()) {
            return $resultado;
        }
        $fonte = $this->curricularesComprovados($this->vinculos([$escola], $ano, $corte));
        if ($fonte['motivo'] !== null) {
            return [...$resultado, 'motivo' => $fonte['motivo']];
        }
        $pessoas = $fonte['linhas']->where('etapa_pnae', $etapa)->pluck('pessoa')->unique();

        return [...$resultado, 'quantidade' => $pessoas->count(), 'motivo' => null];
    }

    /**
     * Mesma fonte do #505, para reutilizar a classificação e a decisão de
     * indisponibilidade sem inferir nome, turma atual ou frequência.
     */
    private function curricularesComprovados(Collection $linhas): array
    {
        $curriculares = collect();
        foreach ($linhas as $v) {
            if (! $this->janelaComprovada($v) || $v->turma_comprovada === null) {
                return ['linhas' => collect(), 'motivo' => 'titularidade_indeterminada'];
            }
            $tipo = (int) $v->class_type;
            if (in_array($tipo, [4, 5], true)) {
                continue;
            }
            if (! in_array($tipo, [6, 9], true) || (int) $v->conflito === 1) {
                return ['linhas' => collect(), 'motivo' => 'titularidade_indeterminada'];
            }
            [$etapa, $motivo] = $this->etapa($v);
            if ($motivo !== null) {
                return ['linhas' => collect(), 'motivo' => 'etapa_indeterminada'];
            }
            $curriculares->push((object) [...(array) $v, 'etapa_pnae' => $etapa]);
        }

        return ['linhas' => $curriculares, 'motivo' => $curriculares->isEmpty() ? 'fonte_indisponivel' : null];
    }

    /**
     * N04: fotografia interna, numérica, em REPEATABLE READ READ ONLY.
     * A autorização e a proteção de divulgação são do chamador.
     * Não retornar IDs de aluno, vínculo ou turma, nem porções sugeridas.
     */
    public function alunosJornadaNoRetrato(array $escolas, SchoolYear $ano, string $corte): array
    {
        $db = DB::connection('tenant');
        $modo = $db->selectOne("SELECT current_setting('transaction_isolation') AS isolamento, current_setting('transaction_read_only') AS leitura");
        if ($db->transactionLevel() !== 1 || $modo->isolamento !== 'repeatable read' || $modo->leitura !== 'on') {
            throw new LogicException('N04 exige fotografia somente leitura.');
        }
        $vazio = ['total' => null, 'parcial' => null, 'integral' => null, 'indeterminada' => null, 'com_marca' => null, 'sem_marca' => null];
        $r = array_fill_keys($escolas, array_fill_keys(array_keys(CardapioVersionadoService::CATEGORIAS), $vazio));
        if ($escolas === [] || $ano->status === 'planned' || $ano->start_date === null || $ano->end_date === null
            || $corte < $ano->start_date->toDateString() || $corte > $ano->end_date->toDateString()
            || $corte > today('America/Sao_Paulo')->toDateString()) {
            return $r;
        }
        $etapas = [1 => 'creche', 2 => 'pre_escola', 3 => 'fundamental_iniciais', 4 => 'fundamental_finais', 5 => 'eja'];
        $linhas = $this->vinculos($escolas, $ano, $corte)->groupBy('escola');
        $bases = [];
        $todos = collect();
        foreach ($escolas as $escola) {
            $fonte = $this->curricularesComprovados($linhas->get($escola, collect()));
            if ($fonte['motivo'] === null) {
                $bases[$escola] = $fonte['linhas'];
                $todos = $todos->concat($fonte['linhas']);
            }
        }

        // T04/S04: só participações AEE formalmente registradas, no
        // estabelecimento ofertante, sem duplicar matrícula curricular.
        // A matrícula curricular de origem precisa estar comprovada no corte.
        $participacoes = $db->table(AdditionalParticipationService::TABLE.' as a')
            ->join('student_enrollments as e', 'e.id', '=', 'a.enrollment_id')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->join('school_classes as t', 't.id', '=', 'a.school_class_id')
            ->where('a.school_year_id', $ano->id)->whereIn('a.offering_school_id', $escolas)
            ->where('a.class_type', 5)->where('a.valid_from', '<=', $corte)
            ->where(fn (Builder $q) => $q->whereNull('a.valid_until')->orWhere('a.valid_until', '>', $corte))
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->where(fn (Builder $q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $corte))
            ->where(fn (Builder $q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>', $corte)->orWhereColumn('e.ended_at', '<', 'e.started_at'))
            ->leftJoinSub(EnrollmentAllocationHistory::atDate($corte), 'h', function (JoinClause $join): void {
                $join->on('h.enrollment_id', '=', 'e.id')->on('h.school_id', '=', 'e.school_id')
                    ->on('h.school_year_id', '=', 'e.school_year_id');
            })->leftJoin('school_classes as c', function (JoinClause $join): void {
                $join->on('c.id', '=', 'h.school_class_id')->on('c.school_id', '=', 'e.school_id')
                    ->on('c.school_year_id', '=', 'e.school_year_id')->whereNull('c.deleted_at');
            })
            ->get(['a.offering_school_id as oferta', 'e.id as matricula', 'e.student_id as pessoa',
                'e.school_id as escola', 'e.started_at', 'e.ended_at', 'e.status', 'h.class_type',
                'h.inep_stage_code', 'h.class_inep_stage_code', 'c.id as turma_comprovada', 't.deleted_at as oferta_excluida'])
            ->groupBy('oferta');
        $aee = [];
        foreach ($escolas as $escola) {
            $adicionais = $participacoes->get($escola, collect());
            // Uma linha legada não comprova ausência nem universo completo.
            if ($adicionais->isEmpty() || $linhas->get($escola, collect())->contains(fn (object $v): bool => (int) $v->class_type === 5)) {
                continue;
            }
            if ($adicionais->contains(fn (object $v): bool => ! $this->janelaComprovada($v)
                || $v->turma_comprovada === null || $v->oferta_excluida !== null || ! in_array((int) $v->class_type, [6, 9], true)
                || $this->etapa($v)[1] !== null)) {
                continue;
            }
            $aee[$escola] = $adicionais->unique('matricula')->values();
            $todos = $todos->concat($aee[$escola]);
        }

        $evidencia = app(ProjecaoTemporalPresenca::class)->evidenciaNoCorte($ano, $todos, $corte);
        $jornadas = $this->jornada->noRetrato($ano, $todos->pluck('turma_comprovada')->unique()->values()->all(), $corte);
        $letivos = app(CoberturaMensalPresenca::class)->diasLetivosNoCorte($escolas, $ano, $corte, $jornadas);
        foreach ($bases as $escola => $base) {
            if ($base->contains(fn (object $v): bool => ! ($evidencia[$v->matricula]['titularidade'] ?? false))) {
                continue;
            }
            foreach ($etapas as $codigo => $etapa) {
                $grupo = $base->where('etapa_pnae', $etapa)->unique('pessoa')->values();
                $r[$escola][$codigo] = $this->resumirAlunosJornada($grupo, $jornadas, $evidencia, $letivos, false);
            }
        }
        foreach ($aee as $escola => $base) {
            if ($base->contains(fn (object $v): bool => ! ($evidencia[$v->matricula]['titularidade'] ?? false))) {
                continue;
            }
            // Jornada curricular da origem, não duração do atendimento AEE.
            // Não transportar presença curricular para a oferta adicional.
            $r[$escola][6] = $this->resumirAlunosJornada($base->unique('pessoa')->values(), $jornadas, $evidencia, [], true);
        }

        return $r;
    }

    private function resumirAlunosJornada(Collection $grupo, array $jornadas, array $evidencia, array $letivos, bool $adicional): array
    {
        $r = ['total' => $grupo->count(), 'parcial' => 0, 'integral' => 0, 'indeterminada' => 0, 'com_marca' => null, 'sem_marca' => null];
        $cobertura = ! $adicional && $grupo->isNotEmpty();
        $marcas = 0;
        foreach ($grupo as $v) {
            $j = $jornadas[$v->turma_comprovada] ?? null;
            if ($j === null || $j['escola'] !== $v->escola) {
                throw new LogicException('Escopo da jornada divergente.');
            }
            $estado = $j['estado'] !== 'comprovado' ? 'indeterminada' : ($j['integral_comprovado'] ? 'integral' : 'parcial');
            $r[$estado]++;
            $cobertura = $cobertura && ($letivos[$v->turma_comprovada] ?? null) === true;
            $marcas += ($evidencia[$v->matricula]['marca'] ?? false) ? 1 : 0;
        }
        if ($cobertura && $marcas > 0) {
            $r['com_marca'] = $marcas;
            $r['sem_marca'] = $r['total'] - $marcas;
        }

        return $r;
    }

    private function coletar(array $escolas, SchoolYear $ano, string $corte): array
    {
        $db = DB::connection('tenant');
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
            'atributos_na_emissao' => today()->toDateString(),
            'estado_validacao_rt' => 'provisorio_N02_N06',
            'rotulo' => 'Diagnóstico provisório: sugestão de presentes e quantidades registradas, não pessoas alimentadas, prescrição ou repasse.',
            'orientacao_alimentar' => ['quantidade_registros' => null, 'motivo' => 'fonte_estruturada_nao_disponivel'],
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        if (! $disponivel || $escolas === []) {
            return $r;
        }

        $inicio = $ano->start_date->toDateString();
        $linhas = $this->vinculos($escolas, $ano, $corte);
        $turmas = $linhas->filter(fn (object $v): bool => $v->turma_comprovada !== null
            && in_array((int) $v->class_type, [6, 9], true))->pluck('turma_comprovada')->unique()->values()->all();
        $jornadas = $this->jornada->noRetrato($ano, $turmas, $corte);

        $calendario = $db->table('school_calendar_days')->where('school_year_id', $ano->id)
            ->where(fn (Builder $q) => $q->whereNull('school_id')->orWhereIn('school_id', $escolas))
            ->whereBetween('date', [$inicio, $corte])->get(['school_id', 'date', 'kind'])
            ->groupBy(fn ($d) => $d->school_id ?? 'rede');
        $registros = $db->table('school_meal_servings')->where('school_year_id', $ano->id)
            ->whereIn('school_id', $escolas)->whereBetween('meal_date', [$inicio, $corte])
            ->get(['school_id', 'meal_date', 'stage', 'meal_type', 'quantity', 'suggested_present', 'confirmed_at', 'updated_at'])
            ->groupBy(['school_id', 'meal_date']);
        $chamadas = $this->chamadasAgregadas($ano, $escolas, $inicio, $corte, $this->legados($ano, $escolas));

        $unidades = array_fill_keys($escolas, $this->vazio());
        $letivosNoCorte = [];
        $mapaCobertura = [];
        foreach ($escolas as $id) {
            $u = &$unidades[$id];
            $dias = $calendario->get('rede', collect())->concat($calendario->get($id, collect()))->groupBy('date');
            if ($dias->isEmpty()) {
                $this->pendencia($u['calendario'], 'calendario_sem_entradas_explicitas');
            }
            $letivosNoCorte[$id] = $this->letivo(new DateTimeImmutable($corte), $dias);
            foreach (new DatePeriod(new DateTimeImmutable($inicio), new DateInterval('P1D'), new DateTimeImmutable($corte), DatePeriod::INCLUDE_END_DATE) as $dia) {
                $data = $dia->format('Y-m-d');
                $letivo = $this->letivo($dia, $dias);
                $itens = $registros->get($id, collect())->get($data, collect());
                $agregado = $chamadas->get($id, collect())->get($data, collect());
                $this->dia($u, $letivo, $itens, $agregado, $corte);
            }
            unset($u);
        }
        foreach ($linhas as $v) {
            $u = &$unidades[$v->escola];
            $tipo = (int) $v->class_type;
            if (! $this->janelaComprovada($v) || $v->turma_comprovada === null) {
                $u['titularidade']['indeterminados']++;
                $this->pendencia($u['titularidade'], 'alocacao_nao_comprovada');
            } elseif (in_array($tipo, [4, 5], true)) {
                $u['titularidade'][$tipo === 4 ? 'complementares' : 'aee']++;
                $this->pendencia($u['titularidade'], 'participacao_adicional_sem_contrato_T04_S04');
            } elseif (! in_array($tipo, [6, 9], true) || (int) $v->conflito === 1) {
                $u['titularidade']['indeterminados']++;
                $this->pendencia($u['titularidade'], (int) $v->conflito === 1 ? 'conflito_de_vinculos' : 'tipo_curricular_nao_comprovado');
            } else {
                $u['titularidade']['curriculares_elegiveis']++;
                [$etapa, $motivo] = $this->etapa($v);
                $u['modalidades'][$etapa ?? 'sem_etapa']++;
                if ($motivo !== null) {
                    $this->pendencia($u['titularidade'], $motivo);
                } elseif ($etapa === 'eja') {
                    $this->pendencia($u['titularidade'], 'modalidade_sem_slot_legado');
                }
                $j = $jornadas[$v->turma_comprovada] ?? null;
                if ($j === null || $j['escola'] !== $v->escola) {
                    throw new LogicException('Escopo da jornada divergente.');
                }
                $estado = match ($j['estado']) {
                    'comprovado' => $j['integral_comprovado'] ? 'integral_comprovado' : 'parcial_comprovado',
                    'inferido' => 'inferido',
                    'divergente' => 'divergente',
                    default => 'desconhecido',
                };
                $u['jornada'][$estado]++;
                if (! in_array($estado, ['integral_comprovado', 'parcial_comprovado'], true)) {
                    $this->pendencia($u['jornada'], 'jornada_'.$estado);
                }
                if ($letivosNoCorte[$v->escola]) {
                    $mapaCobertura[] = [
                        'escola' => $v->escola, 'turma' => $v->turma_comprovada, 'pessoa' => $v->pessoa,
                    ];
                }
            }
            unset($u);
        }
        foreach ($this->coberturaNoCorte($mapaCobertura, $corte) as $linha) {
            $v = &$unidades[$linha->escola]['cobertura_no_corte'];
            $v['esperados'] = (int) $linha->esperados;
            $v['com_marca'] = (int) $linha->com_marca;
            $v['sem_marca_comprovada'] = $v['esperados'] - $v['com_marca'];
            $v['presentes_identificados'] = (int) $linha->presentes;
            foreach (['turma_sem_chamada', 'marca_ausente_ou_concorrente'] as $motivo) {
                if ((int) $linha->$motivo > 0) {
                    $v['pendencias'][$motivo] = (int) $linha->$motivo;
                }
            }
            unset($v);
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

    private function letivo(DateTimeImmutable $dia, Collection $entradas): bool
    {
        $kinds = $entradas->get($dia->format('Y-m-d'), collect())->pluck('kind');

        return $kinds->intersect(['holiday', 'recess', 'non_school_day'])->isEmpty()
            && ((int) $dia->format('N') <= 5 || $kinds->contains('extra_school_day'));
    }

    /** Lote de atributos mínimos para reproduzir a aproximação do legado, nunca a titularidade. */
    private function legados(SchoolYear $ano, array $escolas): Collection
    {
        $linhas = DB::connection('tenant')->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->join('school_classes as t', function (JoinClause $join): void {
                $join->on('t.id', '=', 'e.school_class_id')->on('t.school_id', '=', 'e.school_id')
                    ->on('t.school_year_id', '=', 'e.school_year_id')->whereNull('t.deleted_at');
            })
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereIn('e.status', ['active', 'completed'])->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->get(['e.school_id', 'e.student_id as pessoa', 't.id as turma', 'e.started_at', 'e.ended_at',
                'p.birth_date', 't.stage', 't.name as nome_turma']);
        $referencia = CarbonImmutable::create((int) $ano->year, 3, 31);
        $mapa = [];
        foreach ($linhas as $l) {
            $nascimento = $l->birth_date === null ? null : CarbonImmutable::parse($l->birth_date);
            $idade = $nascimento === null || $nascimento->greaterThan($referencia) ? null : (int) $nascimento->diffInYears($referencia);
            $etapa = match (CensusReadiness::stage($l->stage.' '.$l->nome_turma, $idade)) {
                'creche' => 'creche',
                'pre_escola' => 'pre_escola',
                'fundamental_iniciais', 'fundamental_finais' => 'fundamental',
                default => null,
            };
            // O parâmetro JSON não leva texto, nascimento ou escola:
            // o escopo escolar vem da turma verificada no próprio SELECT.
            if ($etapa !== null) {
                $mapa[] = [
                    'turma' => $l->turma, 'pessoa' => $l->pessoa, 'etapa_legada' => $etapa,
                    'inicio' => $l->started_at, 'fim' => $l->ended_at,
                ];
            }
        }

        return collect($mapa);
    }

    /**
     * Agrega no PostgreSQL antes de materializar em PHP. No máximo três
     * linhas por escola-dia (uma por etapa, ou uma sem etapa se só houver
     * sessão). As marcas e identidades anuais não saem do banco.
     */
    private function chamadasAgregadas(SchoolYear $ano, array $escolas, string $inicio, string $corte, Collection $legados): Collection
    {
        $limite = Carbon::parse($corte, config('app.timezone'))->addDay()->startOfDay()->toIso8601String();
        $rows = DB::connection('tenant')->select(<<<'SQL'
            WITH mapa AS (
                SELECT turma, pessoa, etapa_legada, inicio, fim
                FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS x(turma uuid, pessoa uuid, etapa_legada text, inicio date, fim date)
            ), sessoes AS MATERIALIZED (
                SELECT s.id, t.school_id, t.id AS turma, s.attendance_date AS dia,
                       s.recorded_at, s.last_corrected_at
                FROM attendance_sessions s
                JOIN school_classes t ON t.id = s.school_class_id
                WHERE t.school_year_id = CAST(? AS uuid)
                  AND t.school_id IN (SELECT CAST(id AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS x(id))
                  AND t.deleted_at IS NULL
                  AND s.attendance_date BETWEEN CAST(? AS date) AND CAST(? AS date)
            ), dias AS (
                SELECT s.school_id, s.dia, 1 AS teve_sessao,
                       CAST(bool_or(EXISTS (
                           SELECT 1 FROM attendance_marks m WHERE m.attendance_session_id = s.id
                       )) AS integer) AS teve_marca,
                       CAST(bool_or(s.recorded_at >= CAST(? AS timestamptz)
                           OR COALESCE(s.last_corrected_at >= CAST(? AS timestamptz), false)) AS integer) AS posterior
                FROM sessoes s
                GROUP BY s.school_id, s.dia
            ), candidatos AS MATERIALIZED (
                SELECT s.school_id, s.dia, mapa.pessoa, mapa.etapa_legada,
                       bool_or(m.status = 'present') AS presente
                FROM sessoes s
                JOIN attendance_marks m ON m.attendance_session_id = s.id
                JOIN mapa ON mapa.turma = s.turma AND mapa.pessoa = m.student_id
                  AND (mapa.inicio IS NULL OR mapa.inicio <= s.dia)
                  AND (mapa.fim IS NULL OR mapa.fim >= s.dia)
                WHERE m.status IN ('present', 'absent', 'justified')
                  AND mapa.etapa_legada IN ('creche', 'pre_escola', 'fundamental')
                GROUP BY s.school_id, s.dia, mapa.pessoa, mapa.etapa_legada
            ), ambiguidades AS (
                SELECT school_id, dia, count(*) AS pessoas_ambiguas
                FROM (
                    SELECT school_id, dia, pessoa
                    FROM candidatos
                    GROUP BY school_id, dia, pessoa
                    HAVING count(*) > 1
                ) AS pessoas
                GROUP BY school_id, dia
            ), etapas AS (
                SELECT school_id, dia, etapa_legada,
                       count(*) AS pessoas_com_marca,
                       count(*) FILTER (WHERE presente) AS presentes
                FROM candidatos
                GROUP BY school_id, dia, etapa_legada
            )
            SELECT d.school_id, d.dia, d.teve_sessao, d.teve_marca, d.posterior,
                   COALESCE(a.pessoas_ambiguas, 0) AS pessoas_ambiguas,
                   e.etapa_legada, e.pessoas_com_marca, e.presentes
            FROM dias d
            LEFT JOIN ambiguidades a ON a.school_id = d.school_id AND a.dia = d.dia
            LEFT JOIN etapas e ON e.school_id = d.school_id AND e.dia = d.dia
            SQL, [
            json_encode($legados->all(), JSON_THROW_ON_ERROR), $ano->id,
            json_encode($escolas, JSON_THROW_ON_ERROR), $inicio, $corte, $limite, $limite,
        ]);

        return collect($rows)->groupBy(['school_id', 'dia']);
    }

    /**
     * A cobertura também sai agregada, por escola. A relação de entrada
     * contém somente vínculos curriculares comprovados no corte letivo;
     * a unicidade de sessão/turma/data e marca/sessão/pessoa é do banco.
     */
    private function coberturaNoCorte(array $mapa, string $corte): array
    {
        return DB::connection('tenant')->select(<<<'SQL'
            SELECT x.escola, count(*) AS esperados,
                   count(*) FILTER (WHERE m.status IN ('present', 'absent', 'justified')) AS com_marca,
                   count(*) FILTER (WHERE m.status = 'present') AS presentes,
                   count(*) FILTER (WHERE s.id IS NULL) AS turma_sem_chamada,
                   count(*) FILTER (WHERE s.id IS NOT NULL
                       AND (m.status IS NULL OR m.status NOT IN ('present', 'absent', 'justified'))) AS marca_ausente_ou_concorrente
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS x(escola uuid, turma uuid, pessoa uuid)
            LEFT JOIN attendance_sessions s ON s.school_class_id = x.turma AND s.attendance_date = CAST(? AS date)
            LEFT JOIN attendance_marks m ON m.attendance_session_id = s.id AND m.student_id = x.pessoa
            GROUP BY x.escola
            SQL, [json_encode($mapa, JSON_THROW_ON_ERROR), $corte]);
    }

    /** A mesma aproximação legada, sem zero para etapa sem marca compatível. */
    private function sugestao(Collection $agregado): array
    {
        $contagens = array_fill_keys(array_keys(SchoolMeals::STAGES), null);
        $ambigua = (int) ($agregado->first()?->pessoas_ambiguas ?? 0) > 0;
        if (! $ambigua) {
            foreach ($agregado as $linha) {
                if ($linha->etapa_legada !== null && (int) $linha->pessoas_com_marca > 0) {
                    $contagens[$linha->etapa_legada] = (int) $linha->presentes;
                }
            }
        }

        return [$contagens, $ambigua];
    }

    private function dia(array &$u, bool $letivo, Collection $itens, Collection $agregado, string $corte): void
    {
        $c = &$u['calendario'];
        $s = &$u['sugestao'];
        $p = &$u['porcoes'];
        [$sugestao, $ambigua] = $this->sugestao($agregado);
        $teveSessao = (int) ($agregado->first()?->teve_sessao ?? 0) === 1;
        $conhecidas = array_filter($sugestao, fn (?int $n): bool => $n !== null);
        if ($letivo) {
            $c['dias_letivos']++;
            if ($itens->isEmpty()) {
                $c['dias_letivos_sem_registro']++;
                $this->pendencia($c, 'dia_letivo_sem_registro');
            } else {
                $c['dias_letivos_com_registro']++;
            }
            if ($conhecidas === []) {
                $s['dias_letivos_sem_sugestao_comprovavel']++;
                $this->pendencia($s, ! $teveSessao ? 'dia_letivo_sem_chamada' : ($ambigua ? 'etapa_legada_ambigua' : 'chamada_sem_marca_compativel'));
            } else {
                $s['dias_letivos_com_sugestao_parcial_ou_total']++;
                $s['presencas_identificadas_pessoas_dia'] += array_sum($conhecidas);
                if (count($conhecidas) !== count(SchoolMeals::STAGES)) {
                    $this->pendencia($s, 'etapas_sem_marca_compativel');
                }
            }
        } else {
            if ($itens->isNotEmpty()) {
                $c['dias_nao_letivos_com_registro']++;
                $this->pendencia($c, 'registro_em_dia_nao_letivo');
            }
            if ($teveSessao) {
                $s['dias_nao_letivos_com_chamada']++;
                $this->pendencia($s, 'chamada_em_dia_nao_letivo');
            }
        }
        if ((int) ($agregado->first()?->posterior ?? 0) === 1) {
            $this->pendencia($s, 'chamada_registrada_ou_corrigida_apos_corte');
        }
        $positivo = false;
        foreach ($itens as $item) {
            $p['slots_registrados']++;
            $quantidade = (int) $item->quantity;
            if ($quantidade < 0 || $quantidade > 1000000 || $item->confirmed_at === null) {
                $p['slots_invalidos']++;
                $this->pendencia($p, 'quantidade_ou_confirmacao_invalida');

                continue;
            }
            $p['slots_validos']++;
            $p['quantidade_registrada'] += $quantidade;
            $p[$letivo ? 'quantidade_em_dia_letivo' : 'quantidade_em_dia_nao_letivo'] += $quantidade;
            $p[$letivo ? 'slots_validos_letivos' : 'slots_validos_nao_letivos']++;
            $positivo = $positivo || $quantidade > 0;
            if ($quantidade === 0) {
                $p['slots_zero_confirmado']++;
            }
            if ($this->posterior($item->confirmed_at, $corte) || $this->posterior($item->updated_at, $corte)) {
                $this->pendencia($p, 'registro_confirmado_ou_alterado_apos_corte');
            }
            $atual = $sugestao[$item->stage] ?? null;
            if ($item->suggested_present === null || (int) $item->suggested_present < 0) {
                $this->pendencia($s, 'slot_sem_sugestao_armazenada_comprovavel');
            } elseif ($atual === null) {
                $this->pendencia($s, 'slot_sem_sugestao_atual_comprovavel');
            } else {
                $s['slots_comparaveis']++;
                if ((int) $item->suggested_present !== $atual) {
                    $s['slots_sugestao_divergente']++;
                    $this->pendencia($s, 'sugestao_atual_diverge_da_armazenada');
                }
            }
            if ($atual !== null) {
                $p['slots_com_sugestao_atual']++;
                if ($quantidade !== $atual) {
                    $p['slots_quantidade_diferente_da_sugestao']++;
                }
            }
        }
        if ($positivo) {
            $p['escola_dias_com_quantidade_positiva']++;
        }
        unset($c, $s, $p);
    }

    private function posterior(?string $timestamp, string $corte): bool
    {
        return $timestamp !== null && Carbon::parse($timestamp)->setTimezone(config('app.timezone'))->toDateString() > $corte;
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
            ->select('e.id as matricula', 'e.school_id as escola', 'e.student_id as pessoa', 'e.started_at', 'e.ended_at', 'e.status',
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

    private function vazio(): array
    {
        return [
            'calendario' => ['dias_letivos' => 0, 'dias_letivos_com_registro' => 0, 'dias_letivos_sem_registro' => 0,
                'dias_nao_letivos_com_registro' => 0, 'pendencias' => []],
            'sugestao' => ['dias_letivos_com_sugestao_parcial_ou_total' => 0, 'dias_letivos_sem_sugestao_comprovavel' => 0,
                'dias_nao_letivos_com_chamada' => 0, 'presencas_identificadas_pessoas_dia' => 0,
                'slots_comparaveis' => 0, 'slots_sugestao_divergente' => 0, 'pendencias' => []],
            'porcoes' => ['slots_registrados' => 0, 'slots_validos' => 0, 'slots_invalidos' => 0, 'slots_zero_confirmado' => 0,
                'quantidade_registrada' => 0, 'quantidade_em_dia_letivo' => 0, 'quantidade_em_dia_nao_letivo' => 0,
                'slots_validos_letivos' => 0, 'slots_validos_nao_letivos' => 0,
                'escola_dias_com_quantidade_positiva' => 0, 'slots_com_sugestao_atual' => 0,
                'slots_quantidade_diferente_da_sugestao' => 0, 'pendencias' => []],
            'titularidade' => ['curriculares_elegiveis' => 0, 'aee' => 0, 'complementares' => 0, 'indeterminados' => 0, 'pendencias' => []],
            'modalidades' => array_fill_keys(['creche', 'pre_escola', 'fundamental_iniciais', 'fundamental_finais', 'eja', 'sem_etapa'], 0),
            'jornada' => ['integral_comprovado' => 0, 'parcial_comprovado' => 0, 'inferido' => 0, 'desconhecido' => 0, 'divergente' => 0, 'pendencias' => []],
            'cobertura_no_corte' => ['esperados' => 0, 'com_marca' => 0, 'sem_marca_comprovada' => 0, 'presentes_identificados' => 0, 'pendencias' => []],
        ];
    }

    private function pendencia(array &$grupo, string $motivo): void
    {
        $grupo['pendencias'][$motivo] = ($grupo['pendencias'][$motivo] ?? 0) + 1;
    }

    private function finalizar(array $u): array
    {
        $c = &$u['calendario'];
        $s = &$u['sugestao'];
        $p = &$u['porcoes'];
        $v = &$u['cobertura_no_corte'];
        $c['cobertura_registro_pct'] = $c['dias_letivos'] > 0 ? round(100 * $c['dias_letivos_com_registro'] / $c['dias_letivos'], 1) : null;
        $s['cobertura_sugestao_pct'] = $c['dias_letivos'] > 0 ? round(100 * $s['dias_letivos_com_sugestao_parcial_ou_total'] / $c['dias_letivos'], 1) : null;
        if ($s['dias_letivos_com_sugestao_parcial_ou_total'] === 0) {
            $s['presencas_identificadas_pessoas_dia'] = null;
        }
        if ($s['slots_comparaveis'] === 0) {
            $s['slots_sugestao_divergente'] = null;
        }
        foreach (['quantidade_registrada' => 'slots_validos', 'quantidade_em_dia_letivo' => 'slots_validos_letivos',
            'quantidade_em_dia_nao_letivo' => 'slots_validos_nao_letivos', 'slots_quantidade_diferente_da_sugestao' => 'slots_com_sugestao_atual'] as $campo => $base) {
            if ($p[$base] === 0) {
                $p[$campo] = null;
            }
        }
        $v['cobertura_pct'] = $v['esperados'] > 0 ? round(100 * $v['com_marca'] / $v['esperados'], 1) : null;
        if ($v['com_marca'] === 0) {
            $v['presentes_identificados'] = null;
        }

        return $u;
    }
}
