<?php

namespace App\Attendance;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\PresenceRegistration;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Frequência para o Sistema Presença (condicionalidade de educação do Bolsa
 * Família): cinco períodos bimestrais, mínimo mensal de 60% de 4 a 6 anos
 * incompletos e de 75% de 6 a 18 anos incompletos (Portaria Interministerial
 * MEC/MDS nº 12/2025).
 *
 * O Astuti não guarda quem é beneficiário nem o motivo da baixa frequência:
 * apura a frequência de todos os alunos na faixa etária, e o operador cruza
 * com a lista do próprio Sistema Presença, onde registra o motivo.
 * Falta justificada conta como falta: a justificativa vira motivo no Presença.
 */
final class SistemaPresenca
{
    /** Período => [mês inicial, mês final]. */
    public const PERIODOS = [1 => [2, 3], 2 => [4, 5], 3 => [6, 7], 4 => [8, 9], 5 => [10, 11]];

    public const NOMES_DOS_MESES = [2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro'];

    public const ABAIXO = 'abaixo';

    public const SEM_CHAMADA = 'sem_chamada';

    public const EM_DIA = 'em_dia';

    public const PENDENTE = 'pendente';

    public const SITUACOES = [
        self::ABAIXO => 'Abaixo do mínimo',
        self::SEM_CHAMADA => 'Mês sem frequência registrada',
        self::PENDENTE => 'Vínculo ou fronteira a conferir',
        self::EM_DIA => 'Frequência mínima atingida',
    ];

    /** Período em que a data está, ou o último período encerrado antes dela. */
    public static function periodoDe(CarbonImmutable $data): int
    {
        foreach (self::PERIODOS as $periodo => [$de, $ate]) {
            if ($data->month <= $ate) {
                return max(1, $data->month < $de ? $periodo - 1 : $periodo);
            }
        }

        return 5;
    }

    public static function rotulo(int $periodo): string
    {
        [$de, $ate] = self::PERIODOS[$periodo];

        return $periodo.'º período ('.self::NOMES_DOS_MESES[$de].' e '.self::NOMES_DOS_MESES[$ate].')';
    }

    /** Mínimo exigido pela idade no início do período; null fora da faixa de 4 a 18 anos incompletos. */
    public static function minimo(?int $idade): ?int
    {
        return match (true) {
            $idade === null, $idade < 4, $idade >= 18 => null,
            $idade < 6 => 60,
            default => 75,
        };
    }

    /**
     * Linhas por escola: um aluno por linha, com frequência de cada mês.
     * Consultas fixas, independentemente do número de escolas e alunos.
     *
     * @param  list<string>  $escolas
     * @return Collection<string, list<array>> escola => linhas
     */
    public function para(array $escolas, SchoolYear $ano, int $periodo, ?string $studentId = null, bool $includeBirthDate = false): Collection
    {
        [$mesInicial, $mesFinal] = self::PERIODOS[$periodo];
        $inicio = CarbonImmutable::create($ano->year, $mesInicial, 1);
        $fim = CarbonImmutable::create($ano->year, $mesFinal, 1)->endOfMonth();
        $meses = [$mesInicial, $mesFinal];
        if ($ano->start_date === null || $ano->end_date === null) {
            return collect();
        }

        $matriculas = StudentEnrollment::query()
            ->join('students as aluno', 'aluno.id', '=', 'student_enrollments.student_id')
            ->join('school_classes as turma', 'turma.id', '=', 'student_enrollments.school_class_id')
            ->whereIn('student_enrollments.school_id', $escolas)
            ->where('student_enrollments.school_year_id', $ano->id)
            ->when($studentId !== null, fn ($q) => $q->where('student_enrollments.student_id', $studentId))
            ->whereColumn('turma.school_id', 'student_enrollments.school_id')->whereColumn('turma.school_year_id', 'student_enrollments.school_year_id')
            ->whereNull('turma.deleted_at')
            ->whereIn('student_enrollments.status', ['active', 'transferred', 'left_network', 'abandoned', 'completed', 'corrected_death'])
            ->whereNull('aluno.deleted_at')
            ->where(fn ($q) => $q->whereNull('student_enrollments.started_at')->orWhereDate('student_enrollments.started_at', '<=', $fim->toDateString()))
            ->where(fn ($q) => $q->whereNull('student_enrollments.ended_at')->orWhereDate('student_enrollments.ended_at', '>=', $inicio->toDateString()))
            ->get([
                'student_enrollments.id', 'student_enrollments.student_id', 'student_enrollments.school_id',
                'student_enrollments.school_class_id', 'student_enrollments.status', 'student_enrollments.started_at', 'student_enrollments.ended_at',
                'aluno.full_name', 'aluno.birth_date', 'turma.name as class_name',
            ]);

        $students = $matriculas->pluck('student_id')->unique();
        $paths = app(DailyAttendancePath::class);
        $source = $paths->evidence($ano, $students, Carbon::parse($inicio), Carbon::parse($fim));
        $lancados = PresenceRegistration::query()->where('school_year_id', $ano->id)->where('period', $periodo)
            ->whereIn('school_id', $escolas)->whereIn('student_id', $students)->get()->keyBy(fn ($r) => $r->school_id.'|'.$r->student_id);
        // O hash da fonte fica na auditoria imutável; não precisa de coluna
        // nova nem de guardar nomes, benefício ou motivo oficial.
        $hashes = AuditLog::query()->where('auditable_type', PresenceRegistration::class)
            ->whereIn('auditable_id', $lancados->pluck('id'))
            ->whereIn('action', ['presence_registration.marked', 'presence_registration.remarked'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->get(['auditable_id', 'after'])
            ->unique('auditable_id')->keyBy('auditable_id');

        $linhas = [];
        foreach ($matriculas->groupBy(fn ($m) => $m->school_id.'|'.$m->student_id) as $vinculos) {
            $m = $vinculos->sortByDesc(fn ($v) => $v->status === 'active')->first();
            $idade = $m->birth_date === null ? null : (int) CarbonImmutable::parse($m->birth_date)->diffInYears($inicio, false);
            $minimo = self::minimo($idade);
            if ($minimo === null) {
                continue;
            }
            $porMes = [];
            $situacao = self::EM_DIA;
            $entries = $source['entries']->get($m->student_id, collect());
            $local = $entries->where('school_id', $m->school_id);
            $fingerprint = [];
            $ambiguous = [];
            $countsByMonth = [];
            $dates = [];
            foreach ($source['marks']->get($m->student_id, collect()) as $mark) {
                $matching = $entries->filter(fn (StudentEnrollment $entry): bool => $paths->belongs($entry, $mark));
                if ($matching->isEmpty()) {
                    continue;
                }
                // A mesma evidência diária não pode contribuir duas vezes
                // no mesmo aluno, nem na escola isolada nem na rede.
                $dates[$mark->day][] = [$mark, $matching];
            }
            foreach ($dates as $day => $items) {
                $month = (int) substr($day, 5, 2);
                foreach ($items as [$mark, $matching]) {
                    if ($mark->school_id !== $m->school_id) {
                        continue;
                    }
                    if (count($items) !== 1 || $matching->count() !== 1) {
                        $ambiguous[$month] = true;
                        $fingerprint[] = [$mark->id, $day, 'ambiguous', $mark->version, $mark->updated_at];

                        continue;
                    }
                    $entry = $matching->first();
                    if (! $paths->validWindow($entry) || $source['changed']->contains($entry->id)) {
                        $ambiguous[$month] = true;

                        continue;
                    }
                    $countsByMonth[$month][$mark->status] = ($countsByMonth[$month][$mark->status] ?? 0) + 1;
                    $fingerprint[] = [$entry->id, $mark->id, $day, $mark->status, $mark->version, $mark->updated_at];
                }
            }
            foreach ($local->sortBy('id') as $entry) {
                $fingerprint[] = [$entry->id, $entry->school_class_id, $entry->status, $entry->started_at?->toDateString(), $entry->ended_at?->toDateString()];
                if (! $paths->validWindow($entry) || $source['changed']->contains($entry->id)) {
                    foreach ($meses as $mes) {
                        $monthStart = CarbonImmutable::create($ano->year, $mes, 1);
                        if (($entry->started_at === null || $entry->started_at->toDateString() <= $monthStart->endOfMonth()->toDateString())
                            && ($entry->ended_at === null || $entry->ended_at->toDateString() >= $monthStart->toDateString())) {
                            $ambiguous[$mes] = true;
                        }
                    }
                }
            }
            foreach ($meses as $mes) {
                $contas = array_replace(['present' => 0, 'absent' => 0, 'justified' => 0], $countsByMonth[$mes] ?? []);
                $total = array_sum($contas);
                $pending = isset($ambiguous[$mes]);
                $percentual = $total > 0 && ! $pending ? (int) floor($contas['present'] * 100 / $total) : null;
                $porMes[$mes] = ['percentual' => $percentual, 'faltas' => $contas['absent'] + $contas['justified'], 'justificadas' => $contas['justified'],
                    'aulas' => $total, 'presencas' => $contas['present'], 'pendente' => $pending];
                if ($pending) {
                    $situacao = self::PENDENTE;
                } elseif ($situacao !== self::PENDENTE && $percentual !== null && 100 * $contas['present'] < $minimo * $total) {
                    $situacao = self::ABAIXO;
                } elseif ($percentual === null && $situacao === self::EM_DIA) {
                    $situacao = self::SEM_CHAMADA;
                }
            }
            $hash = hash('sha256', json_encode([$fingerprint, $porMes, $minimo], JSON_THROW_ON_ERROR));
            $somaPresencas = 0;
            $somaAulas = 0;
            foreach ($porMes as $mes => $dados) {
                $somaAulas += $dados['aulas'];
                $somaPresencas += $dados['aulas'] - $dados['faltas'];
            }
            $registro = $lancados->get($m->school_id.'|'.$m->student_id);
            $linhas[$m->school_id][] = [
                'matricula' => $m->id,
                'aluno' => $m->student_id,
                'nome' => $m->full_name,
                'turma' => $m->class_name,
                'idade' => $idade,
                'minimo' => $minimo,
                'meses' => $porMes,
                'bimestre' => $somaAulas > 0 && $situacao !== self::PENDENTE ? (int) floor($somaPresencas * 100 / $somaAulas) : null,
                'situacao' => $situacao,
                'encerrada' => $m->status !== 'active',
                'lancado' => $registro?->registered_at,
                'revisar' => $registro !== null && ($hashes->get($registro->id)?->after['source_hash'] ?? null) !== $hash,
                'source_hash' => $hash,
            ];
            // Só o relatório por período pede a data de nascimento, para
            // distinguir homônimos na reunião intersetorial.
            if ($includeBirthDate) {
                $linhas[$m->school_id][array_key_last($linhas[$m->school_id])]['nascimento'] = $m->birth_date === null
                    ? null : CarbonImmutable::parse($m->birth_date)->format('d/m/Y');
            }
        }

        return collect($linhas)->map(fn (array $lista): array => collect($lista)
            ->sortBy(fn (array $l): string => Str::lower(Str::ascii($l['turma'].'|'.$l['nome'])))->values()->all());
    }
}
