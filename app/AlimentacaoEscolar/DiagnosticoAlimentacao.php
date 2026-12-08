<?php

namespace App\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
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
        $chamadas = $db->table('attendance_sessions as s')
            ->join('school_classes as t', 't.id', '=', 's.school_class_id')
            ->leftJoin('attendance_marks as m', 'm.attendance_session_id', '=', 's.id')
            ->where('t.school_year_id', $ano->id)->whereIn('t.school_id', $escolas)
            ->whereNull('t.deleted_at')->whereBetween('s.attendance_date', [$inicio, $corte])
            ->get(['t.school_id', 't.id as turma', 's.attendance_date as dia', 's.recorded_at', 's.last_corrected_at',
                'm.student_id as pessoa', 'm.status'])
            ->groupBy(['school_id', 'dia']);
        $legados = $this->legados($ano, $escolas);

        $unidades = array_fill_keys($escolas, $this->vazio());
        $letivosNoCorte = [];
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
                $marcas = $chamadas->get($id, collect())->get($data, collect());
                $this->dia($u, $letivo, $itens, $marcas, $legados->get($id, collect()), $data, $corte);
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
                    $u['cobertura_no_corte']['esperados']++;
                    $m = $chamadas->get($v->escola, collect())->get($corte, collect())
                        ->where('turma', $v->turma_comprovada);
                    $valida = $m->where('pessoa', $v->pessoa)->whereIn('status', ['present', 'absent', 'justified']);
                    if ($valida->count() === 1) {
                        $u['cobertura_no_corte']['com_marca']++;
                        if ($valida->first()->status === 'present') {
                            $u['cobertura_no_corte']['presentes_identificados']++;
                        }
                    } else {
                        $u['cobertura_no_corte']['sem_marca_comprovada']++;
                        $this->pendencia($u['cobertura_no_corte'], $m->isEmpty() ? 'turma_sem_chamada' : 'marca_ausente_ou_concorrente');
                    }
                }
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
        foreach ($linhas as $l) {
            $nascimento = $l->birth_date === null ? null : CarbonImmutable::parse($l->birth_date);
            $idade = $nascimento === null || $nascimento->greaterThan($referencia) ? null : (int) $nascimento->diffInYears($referencia);
            $l->etapa_legada = match (CensusReadiness::stage($l->stage.' '.$l->nome_turma, $idade)) {
                'creche' => 'creche',
                'pre_escola' => 'pre_escola',
                'fundamental_iniciais', 'fundamental_finais' => 'fundamental',
                default => null,
            };
            unset($l->birth_date, $l->stage, $l->nome_turma);
        }

        return $linhas->groupBy(['school_id', 'turma', 'pessoa']);
    }

    /** A mesma aproximação legada, mas sem afirmar 0 quando nenhuma marca sustenta a etapa. */
    private function sugestao(Collection $marcas, Collection $legados, string $dia): array
    {
        $pessoas = [];
        foreach ($marcas as $m) {
            if ($m->pessoa === null || ! in_array($m->status, ['present', 'absent', 'justified'], true)) {
                continue;
            }
            $candidatos = $legados->get($m->turma, collect())->get($m->pessoa, collect())
                ->filter(fn ($v) => ($v->started_at === null || $v->started_at <= $dia)
                    && ($v->ended_at === null || $v->ended_at >= $dia));
            foreach ($candidatos as $v) {
                if ($v->etapa_legada !== null) {
                    $pessoas[$m->pessoa][$v->etapa_legada][] = $m->status;
                }
            }
        }
        $contagens = array_fill_keys(array_keys(SchoolMeals::STAGES), null);
        $ambigua = false;
        foreach ($pessoas as $etapas) {
            if (count($etapas) !== 1) {
                $ambigua = true;

                continue;
            }
            $etapa = array_key_first($etapas);
            $contagens[$etapa] = ($contagens[$etapa] ?? 0) + (in_array('present', $etapas[$etapa], true) ? 1 : 0);
        }
        if ($ambigua) {
            // O legado escolheria a primeira etapa; não escolher uma
            // vencedora arbitrária nem publicar um total parcial como exato.
            $contagens = array_fill_keys(array_keys(SchoolMeals::STAGES), null);
        }

        return [$contagens, $ambigua];
    }

    private function dia(array &$u, bool $letivo, Collection $itens, Collection $marcas, Collection $legados, string $dia, string $corte): void
    {
        $c = &$u['calendario'];
        $s = &$u['sugestao'];
        $p = &$u['porcoes'];
        [$sugestao, $ambigua] = $this->sugestao($marcas, $legados, $dia);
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
                $this->pendencia($s, $marcas->isEmpty() ? 'dia_letivo_sem_chamada' : ($ambigua ? 'etapa_legada_ambigua' : 'chamada_sem_marca_compativel'));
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
            if ($marcas->isNotEmpty()) {
                $s['dias_nao_letivos_com_chamada']++;
                $this->pendencia($s, 'chamada_em_dia_nao_letivo');
            }
        }
        if ($marcas->contains(fn ($m) => $this->posterior($m->recorded_at, $corte)
            || $this->posterior($m->last_corrected_at, $corte))) {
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
