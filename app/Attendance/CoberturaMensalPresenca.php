<?php

namespace App\Attendance;

use App\Academics\AulasDoPeriodo;
use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reconciliação diária de cobertura, sem alterar a frequência da projeção temporal. */
final class CoberturaMensalPresenca
{
    public const SITUACOES = [
        'desconhecida' => 'Cobertura desconhecida',
        'completa' => 'Cobertura completa',
        'parcial' => 'Cobertura parcial',
        'sem_chamada' => 'Sem chamada',
        'sem_dias_letivos' => 'Sem dias letivos esperados',
    ];

    private const CONTAGENS = ['dias_esperados', 'dias_com_chamada', 'dias_sem_chamada'];

    private const CONTAGENS_ALUNO = ['dias_com_marca', 'dias_sem_marca', 'dias_com_marca_pendente'];

    public function __construct(
        private readonly ProjecaoTemporalPresenca $projecao,
        private readonly AulasDoPeriodo $aulas,
    ) {}

    /**
     * Escolas previamente autorizadas pelo chamador, dentro do tenant.
     * Retorna por escola o resumo das turmas e as linhas dos vínculos.
     * A projeção original permanece íntegra, inclusive em dias não letivos.
     */
    public function para(array $escolas, SchoolYear $ano, int $mes): Collection
    {
        $projecoes = $this->projecao->para($escolas, $ano, $mes);
        if ($escolas === [] || $ano->start_date === null || $ano->end_date === null) {
            return collect();
        }
        $primeiro = Carbon::create($ano->year, $mes, 1)->startOfDay();
        $inicio = $primeiro->copy()->max($ano->start_date);
        $ultimo = $primeiro->copy()->endOfMonth()->startOfDay()->min($ano->end_date);
        $fim = $ultimo->copy()->min(today());
        if ($inicio->gt($fim)) {
            return collect();
        }
        $de = $inicio->toDateString();
        $ate = $fim->toDateString();
        $periodo = new AcademicPeriod(['starts_on' => $inicio, 'ends_on' => $fim]);
        $db = DB::connection('tenant');

        // As mesmas janelas inclusivas da projeção; a turma só vem do
        // histórico semiaberto. Nenhuma leitura da turma atual do vínculo.
        $vinculos = $db->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->whereIn('e.status', DailyAttendancePath::STATUSES)
            ->where(fn (Builder $q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $ate))
            ->where(fn (Builder $q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>=', $de));
        $historico = $db->table(EnrollmentAllocationHistory::TABLE.' as a')
            ->joinSub((clone $vinculos)->select('e.id', 'e.started_at', 'e.ended_at'), 'v', 'v.id', '=', 'a.enrollment_id')
            ->where('a.school_year_id', $ano->id)->whereIn('a.school_id', $escolas)
            ->whereNotNull('a.school_class_id')
            ->where('a.valid_from', '<=', $ate)
            ->where(fn (Builder $q) => $q->whereNull('a.valid_until')
                ->orWhere(fn (Builder $q) => $q->where('a.valid_until', '>', $de)->whereColumn('a.valid_until', '>', 'a.valid_from')))
            ->get(['a.enrollment_id', 'a.school_id', 'a.school_class_id', 'a.valid_from', 'a.valid_until', 'v.started_at', 'v.ended_at']);
        $turmas = $historico->pluck('school_class_id')->unique()->values();
        $alocacoes = $historico->groupBy('enrollment_id');
        // O calendário armazena exceções, não uma linha para cada dia.
        // Sem qualquer entrada aplicável no mês, não há como provar que
        // foi configurado ou que simplesmente não tem exceções.
        $calendario = SchoolCalendarDay::query()->where('school_year_id', $ano->id)
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $escolas))
            ->whereBetween('date', [$de, $ultimo->toDateString()])
            ->get(['school_id', 'date', 'kind'])->groupBy(fn ($dia) => $dia->school_id ?? 'rede');
        $censos = SchoolClassCensus::query()->whereIn('school_class_id', $turmas)
            ->get(['school_class_id', ...array_map(fn ($dia) => 'schedule_'.$dia, array_keys(SchoolClassCensus::DAYS))])
            ->keyBy('school_class_id');
        $sessoes = $db->table('attendance_sessions')->whereIn('school_class_id', $turmas)
            ->whereBetween('attendance_date', [$de, $ate]);
        $chamadas = (clone $sessoes)->get(['id', 'school_class_id', 'attendance_date'])
            ->groupBy('school_class_id')->map(fn (Collection $rows) => $rows->keyBy('attendance_date'));
        $marcas = $db->table('attendance_marks')->whereIn('attendance_session_id', (clone $sessoes)->select('id'))
            ->whereIn('student_id', (clone $vinculos)->select('e.student_id'))
            ->get(['attendance_session_id', 'student_id', 'status'])->groupBy('attendance_session_id')
            ->map(fn (Collection $rows) => $rows->keyBy('student_id'));

        $resultado = [];
        $previstas = [];
        foreach (array_unique($escolas) as $escola) {
            $dias = $calendario->get('rede', collect())->concat($calendario->get($escola, collect()));
            $conhecido = $dias->isNotEmpty();
            $resumoTurmas = [];
            foreach ($historico->where('school_id', $escola)->pluck('school_class_id')->unique() as $turma) {
                $contagem = $this->contagens($conhecido, false);
                $datas = $conhecido ? $this->aulas->datas($ano, $periodo, $dias, $censos->get($turma)) : [];
                $previstas[$turma] = $datas;
                foreach ($datas as $dia) {
                    $temChamada = $chamadas->get($turma, collect())->has($dia);
                    $this->contarDia($contagem, $temChamada);
                }
                $resumoTurmas[$turma] = ['turma' => $turma, ...$contagem, ...$this->situacao($contagem, $conhecido, false, false)];
            }

            $linhas = [];
            foreach ($projecoes->get($escola, []) as $projecao) {
                $linhas[] = $this->vinculo($projecao, $alocacoes->get($projecao['matricula'], collect()), $previstas, $chamadas, $marcas, $conhecido);
            }
            $resultado[$escola] = [
                'calendario_conhecido' => $conhecido,
                'turmas' => array_values($resumoTurmas),
                'vinculos' => $linhas,
            ];
        }

        return collect($resultado);
    }

    /**
     * Calendário conhecido no mês, como em para(), mas apenas o dia
     * selecionado e os horários comprovados no corte (T03), nunca o
     * horário atual atribuído retroativamente. Uso interno de N04.
     */
    public function diasLetivosNoCorte(array $escolas, SchoolYear $ano, string $dia, array $jornadas): array
    {
        $date = Carbon::parse($dia);
        $inicio = max($date->copy()->startOfMonth()->toDateString(), $ano->start_date->toDateString());
        $fim = min($date->copy()->endOfMonth()->toDateString(), $ano->end_date->toDateString());
        $calendario = SchoolCalendarDay::query()->where('school_year_id', $ano->id)
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $escolas))
            ->whereBetween('date', [$inicio, $fim])->get(['school_id', 'date', 'kind'])
            ->groupBy(fn ($d) => $d->school_id ?? 'rede');
        $periodo = new AcademicPeriod(['starts_on' => $date, 'ends_on' => $date]);
        $resultado = [];
        foreach ($jornadas as $turma => $jornada) {
            $dias = $calendario->get('rede', collect())->concat($calendario->get($jornada['escola'], collect()));
            if ($dias->isEmpty() || $jornada['estado'] !== 'comprovado') {
                $resultado[$turma] = null;

                continue;
            }
            $censo = new SchoolClassCensus;
            foreach ($jornada['dias_informados'] as $weekday) {
                // AulasDoPeriodo usa apenas a existência do horário.
                $censo->setAttribute('schedule_'.$weekday, 'comprovado');
            }
            $resultado[$turma] = in_array($dia, $this->aulas->datas($ano, $periodo, $dias, $censo), true);
        }

        return $resultado;
    }

    private function vinculo(array $projecao, Collection $historico, array $previstas, Collection $chamadas, Collection $marcas, bool $conhecido): array
    {
        $pendencias = collect($projecao['pendencias'])->groupBy('dia');
        $duplicadas = $pendencias->filter(fn (Collection $items): bool => $items->contains(
            fn (array $p): bool => in_array($p['motivo'], ['marcas_duplicadas', 'fronteira_com_duas_escolas'], true)))->count();
        $contagem = $this->contagens($conhecido);
        $turmas = [];
        // Os intervalos de um vínculo não se sobrepõem por restrição do
        // banco. Uma alocação antiga nunca recebe dias da turma seguinte.
        foreach ($historico as $a) {
            $turma = $a->school_class_id;
            $turmas[$turma] ??= $this->contagens($conhecido);
            foreach ($previstas[$turma] ?? [] as $dia) {
                if ($dia < $a->valid_from || ($a->valid_until !== null && $dia >= $a->valid_until)
                    || ($a->started_at !== null && $dia < $a->started_at)
                    || ($a->ended_at !== null && $dia > $a->ended_at)) {
                    continue;
                }
                $sessao = $chamadas->get($turma, collect())->get($dia);
                $this->contarDia($turmas[$turma], $sessao !== null);
                if ($sessao === null) {
                    continue;
                }
                $marca = $marcas->get($sessao->id, collect())->get($projecao['aluno']);
                $campo = match (true) {
                    $marca === null => 'dias_sem_marca',
                    $pendencias->has($dia) || ! in_array($marca->status, ['present', 'absent', 'justified'], true) => 'dias_com_marca_pendente',
                    default => 'dias_com_marca',
                };
                $turmas[$turma][$campo]++;
            }
        }
        $detalhes = [];
        foreach ($turmas as $turma => $dados) {
            if ($conhecido) {
                foreach ($dados as $campo => $quantidade) {
                    $contagem[$campo] += $quantidade;
                }
            }
            $detalhes[] = ['turma' => $turma, ...$dados];
        }
        $temPendencia = $projecao['pendencias'] !== [];
        // A projeção e a cobertura são leituras distintas; uma divergência
        // de contagem não pode parecer uma cobertura completa.
        $divergente = $conhecido && $contagem['dias_com_marca'] > $projecao['dias_com_chamada'];

        return [
            'aluno' => $projecao['aluno'], 'matricula' => $projecao['matricula'],
            ...$contagem,
            'dias_com_marcas_duplicadas' => $duplicadas,
            'pendencias' => $projecao['pendencias'],
            'fonte_divergente' => $divergente,
            ...$this->situacao($contagem, $conhecido, $temPendencia, $divergente),
            'turmas' => $detalhes,
            'projecao' => $projecao,
        ];
    }

    private function contagens(bool $conhecido, bool $aluno = true): array
    {
        return array_fill_keys($aluno ? [...self::CONTAGENS, ...self::CONTAGENS_ALUNO] : self::CONTAGENS, $conhecido ? 0 : null);
    }

    private function contarDia(array &$contagem, bool $chamada): void
    {
        $contagem['dias_esperados']++;
        $contagem[$chamada ? 'dias_com_chamada' : 'dias_sem_chamada']++;
    }

    private function situacao(array $contagem, bool $conhecido, bool $pendente, bool $divergente): array
    {
        $estado = match (true) {
            ! $conhecido => 'desconhecida',
            $pendente || $divergente => 'parcial',
            $contagem['dias_esperados'] === 0 => 'sem_dias_letivos',
            $contagem['dias_com_chamada'] === 0 => 'sem_chamada',
            $contagem['dias_sem_chamada'] > 0 || ($contagem['dias_sem_marca'] ?? 0) > 0 || ($contagem['dias_com_marca_pendente'] ?? 0) > 0 => 'parcial',
            default => 'completa',
        };

        return ['situacao' => $estado, 'rotulo' => self::SITUACOES[$estado]];
    }
}
