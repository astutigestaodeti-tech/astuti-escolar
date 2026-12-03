<?php

namespace App\Attendance;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\AulasDoPeriodo;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class DailyAttendanceReconciliation
{
    public const STATES = [
        'expected' => 'Esperada (dia em curso)',
        'uncertain' => 'Vínculo incerto',
        'complete' => 'Completa',
        'incomplete' => 'Incompleta',
        'missing' => 'Sem chamada',
        'future' => 'Futura',
        'interrupted' => 'Interrompida / não letiva',
        'review' => 'Em revisão offline',
    ];

    public const COUNTS = ['expected', 'registered', 'complete', 'missing', 'incomplete', 'review', 'today_pending', 'outside_calendar', 'present', 'absent', 'justified', 'uncertain_links'];

    /** Uma carga de fontes por seleção de ano, sem consulta por aluno, dia, turma ou escola. */
    public function forClasses(Collection $classes, SchoolYear $year, Carbon $from, Carbon $until, Carbon $cutoff, bool $nominal = false, ?string $stageGroup = null, bool $daily = false): array
    {
        $from = $from->copy()->max($year->start_date)->startOfDay();
        $until = $until->copy()->min($year->end_date)->startOfDay();
        $classes = $classes->filter(fn (SchoolClass $class): bool => $class->school_year_id === $year->id)->values();
        if ($from->gt($until) || $classes->isEmpty()) {
            return [];
        }
        $ids = $classes->pluck('id');
        $schools = $classes->pluck('school_id')->unique();
        $calendar = SchoolCalendarDay::query()->where('school_year_id', $year->id)
            ->where(fn ($query) => $query->whereNull('school_id')->orWhereIn('school_id', $schools))
            ->whereBetween('date', [$from->toDateString(), $until->toDateString()])
            ->get(['school_id', 'date', 'kind'])->groupBy(fn ($day) => $day->school_id ?? 'network');
        $censuses = SchoolClassCensus::query()->whereIn('school_class_id', $ids)->get()->keyBy('school_class_id');
        $policies = app(AssessmentCalculation::class)->policies($year->id);
        $enrollments = StudentEnrollment::query()->join('students as aluno', 'aluno.id', '=', 'student_enrollments.student_id')
            ->where('student_enrollments.school_year_id', $year->id)->whereIn('student_enrollments.school_class_id', $ids)
            ->whereIn('student_enrollments.status', ['active', 'transferred', 'left_network', 'abandoned', 'completed', 'deceased', 'corrected_death'])
            ->whereNull('aluno.deleted_at')
            ->where(fn ($query) => $query->whereNull('student_enrollments.started_at')->orWhereDate('student_enrollments.started_at', '<=', $until))
            ->where(fn ($query) => $query->whereNull('student_enrollments.ended_at')->orWhereDate('student_enrollments.ended_at', '>=', $from))
            ->get(['student_enrollments.id', 'student_enrollments.student_id', 'student_enrollments.school_id',
                'student_enrollments.school_class_id', 'student_enrollments.inep_stage_code', 'student_enrollments.status',
                'student_enrollments.started_at', 'student_enrollments.ended_at', ...($nominal ? ['aluno.full_name'] : [])])
            ->groupBy('school_class_id');
        $sessions = AttendanceSession::query()->whereIn('school_class_id', $ids)
            ->whereBetween('attendance_date', [$from->toDateString(), min($until->toDateString(), $cutoff->toDateString())])
            ->get(['id', 'school_class_id', 'attendance_date'])->groupBy('school_class_id');
        $marks = AttendanceMark::query()->whereIn('attendance_session_id', $sessions->flatten(1)->pluck('id'))
            ->get(['attendance_session_id', 'student_id', 'status'])->groupBy('attendance_session_id')
            ->map(fn (Collection $items): Collection => $items->keyBy('student_id'));
        $reviews = AttendanceOperation::query()->whereIn('school_class_id', $ids)->where('status', 'review')
            ->whereBetween('attendance_date', [$from->toDateString(), min($until->toDateString(), $cutoff->toDateString())])
            ->get(['school_class_id', 'attendance_date'])->groupBy('school_class_id');
        $superseded = app(DailyAttendancePath::class)->supersededTransferMarks($year, $enrollments->flatten(1)->pluck('id'), $from, $until->copy()->min($cutoff));
        $period = new AcademicPeriod(['starts_on' => $from, 'ends_on' => $until]);
        $reports = [];
        foreach ($classes as $class) {
            $census = $censuses->get($class->id);
            $planned = app(AulasDoPeriodo::class)->datas($year, $period, ($calendar->get('network') ?? collect())->concat($calendar->get($class->school_id) ?? collect()), $census);
            $entries = ($enrollments->get($class->id) ?? collect())->where('school_id', $class->school_id);
            $selectedEntries = $stageGroup === null ? $entries : $entries->filter(fn (StudentEnrollment $entry): bool => (AssessmentStage::forEnrollment($census?->inep_stage_code, $entry) ?? 'unknown') === $stageGroup);
            if ($stageGroup !== null) {
                $regularGroup = AssessmentStage::group($census?->inep_stage_code);
                if ($selectedEntries->isEmpty() && $regularGroup !== $stageGroup) {
                    continue;
                }
            }
            $reports[$class->id] = $this->reconcile($class, $from, $until, $cutoff, $planned,
                $entries,
                $sessions->get($class->id) ?? collect(), $marks, $reviews->get($class->id) ?? collect(), $census?->inep_stage_code, $policies, $nominal, $stageGroup === null ? null : $selectedEntries->pluck('id')->flip(), $daily, $superseded);
        }

        return $reports;
    }

    private function reconcile(SchoolClass $class, Carbon $from, Carbon $until, Carbon $cutoff, array $planned, Collection $entries, Collection $sessions, Collection $marks, Collection $reviews, ?int $classCode, Collection $policies, bool $nominal, ?Collection $selectedLinks, bool $daily, array $superseded): array
    {
        $planned = array_fill_keys($planned, true);
        $sessions = $sessions->keyBy(fn (AttendanceSession $session): string => $session->attendance_date->toDateString());
        $reviews = $reviews->groupBy(fn (AttendanceOperation $operation): string => $operation->attendance_date->toDateString());
        $links = [];
        $totals = array_fill_keys(self::COUNTS, 0);
        foreach ($entries as $entry) {
            if ($selectedLinks !== null && ! $selectedLinks->has($entry->id)) {
                continue;
            }
            $uncertain = $entry->started_at === null || ($entry->status !== 'active' && $entry->ended_at === null)
                || ($entry->status === 'active' && $entry->ended_at !== null)
                || ($entry->ended_at !== null && $entry->started_at !== null && $entry->ended_at->lt($entry->started_at));
            $totals['uncertain_links'] += (int) $uncertain;
            $code = AssessmentStage::enrollmentCode($classCode, $entry);
            $minimum = $this->minimum($code, $policies);
            $links[$entry->id] = [
                'name' => $nominal ? $entry->full_name : null, 'window_uncertain' => $uncertain,
                'minimum' => $minimum, 'no_retention' => AssessmentStage::group($code) === 'infant',
                'expected' => 0, 'registered' => 0, 'present' => 0, 'absent' => 0, 'justified' => 0, 'days' => [],
            ];
        }
        $days = [];
        $today = $cutoff->toDateString();
        for ($date = $from->copy(); $date->lte($until); $date->addDay()) {
            $key = $date->toDateString();
            $future = $key > $today;
            $letivo = isset($planned[$key]);
            $session = $sessions->get($key);
            $review = $reviews->has($key);
            $roster = $entries->filter(fn (StudentEnrollment $entry): bool => ($entry->started_at === null || $entry->started_at->lte($date))
                && ($entry->ended_at === null || $entry->ended_at->gte($date)))->groupBy('student_id');
            $dayMarks = $session === null ? collect() : ($marks->get($session->id) ?? collect());
            if ($selectedLinks !== null) {
                // Preserve o conjunto completo de vínculos por aluno para não
                // resolver artificialmente sobreposição de janelas entre etapas.
                $roster = $roster->filter(fn (Collection $studentLinks): bool => $studentLinks->contains(fn (StudentEnrollment $entry): bool => $selectedLinks->has($entry->id)));
                // A coleção Eloquent usa a chave primária do modelo em only().
                // Aqui o índice é student_id, não o id da marca (nem foi carregado).
                $dayMarks = $dayMarks->filter(fn (AttendanceMark $mark, string $studentId): bool => $roster->has($studentId));
            }
            $counts = ['present' => 0, 'absent' => 0, 'justified' => 0];
            $marked = 0;
            $ambiguous = 0;
            foreach ($roster as $studentId => $studentLinks) {
                if ($studentLinks->count() !== 1) {
                    $ambiguous++;
                    foreach ($studentLinks as $link) {
                        if (! isset($links[$link->id])) {
                            continue;
                        }
                        $links[$link->id]['window_uncertain'] = true;
                        if ($nominal) {
                            $links[$link->id]['days'][$key] = ['expected' => $letivo && ! $future, 'registered' => $session !== null, 'mark' => null, 'review' => $review, 'state' => 'uncertain'];
                        }
                    }

                    continue;
                }
                $entry = $studentLinks->first();
                if (isset($superseded[$entry->id.'|'.$key])) {
                    // A chamada válida do destino resolve a fronteira; não
                    // esperar uma segunda marca nem sinalizar falta na origem.
                    $roster->forget($studentId);
                    $dayMarks->forget($studentId);
                    if ($nominal) {
                        $links[$entry->id]['days'][$key] = ['expected' => false, 'registered' => false, 'mark' => null, 'review' => false, 'state' => 'interrupted'];
                    }

                    continue;
                }
                $status = $future ? null : $dayMarks->get($studentId)?->status;
                $recorded = $status !== null && isset($counts[$status]);
                $expected = $letivo && ! $future;
                if ($expected) {
                    $links[$entry->id]['expected']++;
                    $links[$entry->id]['registered'] += (int) ($session !== null);
                }
                if ($recorded) {
                    $marked++;
                    $counts[$status]++;
                    $links[$entry->id][$status]++;
                }
                if ($nominal) {
                    $links[$entry->id]['days'][$key] = ['expected' => $expected, 'registered' => $session !== null,
                        'mark' => $recorded ? $status : null, 'review' => $review,
                        'state' => match (true) {
                            ! $letivo => 'interrupted',
                            $future => 'future',
                            $review => 'review',
                            $recorded => 'complete',
                            $key === $today => 'expected',
                            $session !== null => 'incomplete',
                            default => 'missing',
                        }];
                }
            }
            $expected = $letivo && ! $future;
            $incomplete = $session !== null && ($marked !== $roster->count() || $ambiguous > 0 || $dayMarks->count() !== $marked);
            $state = match (true) {
                ! $letivo => 'interrupted',
                $future => 'future',
                $review => 'review',
                $session !== null && ! $incomplete => 'complete',
                $key === $today => 'expected',
                $incomplete => 'incomplete',
                default => 'missing',
            };
            $totals['expected'] += (int) $expected;
            $totals['registered'] += (int) ($expected && $session !== null);
            $totals['complete'] += (int) ($expected && $session !== null && ! $incomplete && ! $review);
            $totals['missing'] += (int) ($expected && $key < $today && $session === null && ! $review);
            $totals['incomplete'] += (int) ($expected && $key < $today && $incomplete && ! $review);
            $totals['review'] += (int) $review;
            $totals['today_pending'] += (int) ($state === 'expected');
            $totals['outside_calendar'] += (int) (! $letivo && $session !== null);
            foreach ($counts as $status => $count) {
                $totals[$status] += $count;
            }
            if ($nominal || $daily) {
                $days[] = ['date' => $key, 'state' => $state, 'expected' => $expected, 'registered' => $session !== null,
                    'review' => $review, 'incomplete' => $incomplete, 'roster' => $roster->count(), 'marked' => $marked,
                    'ambiguous' => $ambiguous, ...$counts];
            }
        }
        foreach ($links as &$link) {
            $link = self::percentages($link);
            $link['below_minimum'] = $link['marks'] > 0 && $link['minimum'] !== null && ! $link['window_uncertain']
                ? 100 * $link['present'] < $link['minimum'] * $link['marks'] : null;
            if ($link['window_uncertain']) {
                $link['coverage'] = null;
            }
        }
        unset($link);
        $totals['uncertain_links'] = count(array_filter($links, fn (array $link): bool => $link['window_uncertain']));

        return ['class_id' => $class->id, 'class_name' => $class->name, 'school_id' => $class->school_id,
            'totals' => self::percentages($totals), 'days' => $days, 'links' => $nominal ? $links : []];
    }

    /** Percentuais brutos; o arredondamento é responsabilidade da apresentação. */
    public static function percentages(array $counts): array
    {
        $marks = $counts['present'] + $counts['absent'] + $counts['justified'];

        return [...$counts, 'marks' => $marks, 'frequency' => $marks === 0 ? null : 100 * $counts['present'] / $marks,
            'coverage' => $counts['expected'] === 0 ? null : 100 * $counts['registered'] / $counts['expected']];
    }

    public static function aggregate(array $reports): array
    {
        $totals = array_fill_keys(self::COUNTS, 0);
        foreach ($reports as $report) {
            foreach (self::COUNTS as $key) {
                $totals[$key] += $report['totals'][$key];
            }
        }

        return self::percentages($totals);
    }

    private function minimum(?int $code, Collection $policies): ?float
    {
        $group = AssessmentStage::group($code);
        $policy = app(AssessmentCalculation::class)->forGroup($policies, $group);

        return match ($group) {
            'early', 'late' => max(75, (float) $policy['attendance_minimum']),
            'infant' => $code === 2 ? 60.0 : null,
            'eja' => (float) $policy['attendance_minimum'],
            default => null,
        };
    }
}
