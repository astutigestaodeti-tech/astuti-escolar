<?php

namespace App\Attendance;

use App\Academics\AssessmentStage;
use App\Calendar\SchoolCalendar;
use App\Models\Tenant\ActiveSearchParameter;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ActiveSearchAlerts
{
    public function year(): ?SchoolYear
    {
        return SchoolYear::query()->where('start_date', '<=', today())->where('end_date', '>=', today())
            ->orderByDesc('year')->first()
            ?? SchoolYear::query()->where('status', 'active')->orderByDesc('year')->first();
    }

    public function parameters(SchoolYear $year): array
    {
        $saved = ActiveSearchParameter::query()->where('school_year_id', $year->id)->first();

        return ['days' => $saved?->consecutive_days ?? 5, 'percentage' => $saved?->monthly_percentage ?? 75];
    }

    public function enrollments(School $school, SchoolYear $year, ?string $classId = null, bool $summaryOnly = false): Collection
    {
        return StudentEnrollment::query()->where('school_id', $school->id)
            ->where('school_year_id', $year->id)->where('status', 'active')
            ->whereNull('ended_at')->whereNotNull('school_class_id')
            ->when($classId, fn ($query) => $query->where('school_class_id', $classId))
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->whereHas('schoolClass', fn ($query) => $query->where('school_id', $school->id)
                ->where('school_year_id', $year->id)->where('status', 'active')->whereNull('deleted_at'))
            ->when(! $summaryOnly, fn ($query) => $query->with(['student', 'schoolClass']))
            ->select($summaryOnly ? ['id', 'student_id', 'school_class_id', 'school_id', 'school_year_id', 'inep_stage_code', 'started_at', 'ended_at'] : ['student_enrollments.*'])
            ->addSelect(['alert_class_stage_code' => SchoolClassCensus::query()->select('inep_stage_code')
                ->whereColumn('school_class_id', 'student_enrollments.school_class_id')])
            ->get();
    }

    public function summaries(School $school, SchoolYear $year, Collection $enrollments, Carbon $day): array
    {
        return $this->summarize($school, $year, $enrollments, $day, true);
    }

    /** Triagem leve para o painel diário, sem reconstrução de trajetória anual. */
    public function pedagogicalSummaries(School $school, SchoolYear $year, Collection $enrollments, Carbon $day): array
    {
        return $this->summarize($school, $year, $enrollments, $day, false);
    }

    private function summarize(School $school, SchoolYear $year, Collection $enrollments, Carbon $day, bool $includeAnnual): array
    {
        if ($enrollments->isEmpty() || $year->start_date === null || $year->end_date === null) {
            return [];
        }
        $end = min($day->toDateString(), $year->end_date->toDateString(), today()->toDateString());
        $start = $year->start_date->toDateString();
        if ($end < $start) {
            return [];
        }
        $settings = $this->parameters($year);
        $versions = app(AttendanceAlertPolicy::class)->versions($year, $settings);
        $annual = $includeAnnual ? app(AnnualAttendanceAlerts::class)->summarize($year, $enrollments, $day, $versions) : [];
        $calendar = app(SchoolCalendar::class)->entries($year->id, $school->id)
            ->groupBy(fn ($entry) => $entry->date->toDateString());
        $sessions = AttendanceSession::query()->whereIn('school_class_id', $enrollments->pluck('school_class_id')->unique())
            ->whereBetween('attendance_date', [$start, $end])
            ->with(['marks' => fn ($query) => $query->whereIn('student_id', $enrollments->pluck('student_id')->unique())
                ->select('id', 'attendance_session_id', 'student_id', 'status')])
            ->get()->groupBy('school_class_id');
        // Indexa as marcas uma única vez por sessão, em vez de procurar
        // linearmente cada aluno em todas as chamadas da turma.
        $indexed = $sessions->map(fn (Collection $classSessions): Collection => $classSessions->mapWithKeys(
            fn ($session): array => [$session->attendance_date->toDateString() => $session->marks->groupBy('student_id')->map(fn (Collection $marks) => $marks->first()->status)]
        ));
        $schoolDays = [];
        for ($date = Carbon::parse($start); $date->toDateString() <= $end; $date->addDay()) {
            $key = $date->toDateString();
            $kinds = ($calendar->get($key) ?? collect())->pluck('kind');
            if ($kinds->intersect(['holiday', 'recess', 'non_school_day'])->isEmpty()
                && ($date->isWeekday() || $kinds->contains('extra_school_day'))) {
                $schoolDays[] = $key;
            }
        }
        $monthStart = max($start, Carbon::parse($end)->startOfMonth()->toDateString());
        $result = [];
        foreach ($enrollments as $entry) {
            $marks = ($indexed->get($entry->school_class_id) ?? collect())->map(
                fn (Collection $marks) => $marks->get($entry->student_id)
            );
            // Não apagar um alerta só porque a próxima chamada ainda não foi feita.
            $lastRecorded = $marks->filter()->keys()->sort()->last();
            $entryEnd = min($end, $entry->ended_at?->toDateString() ?? $end, $lastRecorded ?? $start);
            $streak = 0;
            $present = 0;
            $monthCount = 0;
            $absences = 0;
            $justified = 0;
            $entryStart = max($start, $entry->started_at?->toDateString() ?? $start);
            foreach ($schoolDays as $key) {
                if ($key < $entryStart) {
                    continue;
                }
                if ($key > $entryEnd) {
                    break;
                }
                $mark = $marks->get($key);
                // Sem chamada não se presume falta nem presença: o dia não conta e
                // não interrompe a sequência. Presença ou justificativa interrompem.
                if ($mark === null) {
                    continue;
                }
                $streak = $mark === 'absent' ? $streak + 1 : 0;
                $absences += $mark === 'absent' ? 1 : 0;
                $justified += $mark === 'justified' ? 1 : 0;
                if ($key >= $monthStart && in_array($mark, ['present', 'absent', 'justified'], true)) {
                    $monthCount++;
                    $present += $mark === 'present' ? 1 : 0;
                }
            }
            $recentDays = array_values(array_filter($schoolDays, fn (string $date): bool => $date >= $entryStart
                && ($entry->ended_at === null || $date <= $entry->ended_at->toDateString())
                && ($date < $end || $end < today()->toDateString() || $marks->get($date) !== null)));
            $lastThree = array_slice($recentDays, -3);
            $regularReturn = count($lastThree) === 3 && collect($lastThree)->every(fn (string $date): bool => $marks->get($date) === 'present');
            $percentage = $monthCount === 0 ? null : round(100 * $present / $monthCount, 2);
            $layer = $annual[$entry->id] ?? null;
            $classCode = $entry->alert_class_stage_code === null ? null : (int) $entry->alert_class_stage_code;
            $modality = AttendanceAlertPolicy::modality(AssessmentStage::enrollmentCode($classCode, $entry));
            $entrySettings = $layer['settings'] ?? $versions->get($modality);
            $pedagogical = $streak >= $entrySettings['days'] || ($monthCount > 0 && 100 * $present < $entrySettings['percentage'] * $monthCount);
            $result[$entry->id] = [
                'streak' => $streak,
                'absences' => $absences,
                'justified' => $justified,
                'monthly' => $percentage,
                'month' => substr($end, 0, 7),
                'alert' => $pedagogical,
                'pedagogical_alert' => $pedagogical,
                'regular_return' => $regularReturn,
                'annual_risk' => $layer['annual_risk'] ?? false,
                'legal_trigger' => $layer['legal_trigger'] ?? false,
                'legal_review' => $layer['legal_review'] ?? false,
                'annual' => $layer,
                'requires_review' => $pedagogical || ($layer['annual_risk'] ?? false) || ($layer['legal_trigger'] ?? false)
                    || ($layer['legal_review'] ?? false) || ($layer['pending'] ?? false),
            ];
        }

        return $result;
    }
}
