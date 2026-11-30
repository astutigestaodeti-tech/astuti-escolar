<?php

namespace App\Academics;

use App\Calendar\SchoolCalendar;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use Illuminate\Support\Carbon;

final class ClassDiary
{
    public function __construct(
        private readonly AulasDoPeriodo $aulas,
        private readonly SchoolCalendar $calendar,
        private readonly LessonDiary $lessons,
    ) {}

    public function forPeriod(SchoolClass $class, AcademicPeriod $period, bool $viewContent, Carbon $today): array
    {
        $year = $class->schoolYear;
        $entries = $this->calendar->entries($class->school_year_id, $class->school_id);
        $dates = $this->aulas->datas($year, $period, $entries, SchoolClassCensus::query()->find($class->id));
        $sessions = AttendanceSession::query()->where('school_class_id', $class->id)
            ->whereBetween('attendance_date', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])
            ->whereDate('attendance_date', '<=', $today->toDateString())
            ->select(['id', 'attendance_date'])
            ->withCount([
                'marks as present_count' => fn ($query) => $query->where('status', 'present'),
                'marks as absent_count' => fn ($query) => $query->whereIn('status', ['absent', 'justified']),
            ])->get()->keyBy(fn (AttendanceSession $session): string => $session->attendance_date->toDateString());

        $records = collect();
        $polivalent = false;
        if ($viewContent) {
            $polivalent = $this->lessons->polivalent($class);
            // Apenas metadados do lançamento; não carrega conteúdo, BNCC ou observações.
            $records = LessonRecord::query()->where('lesson_records.school_class_id', $class->id)
                ->whereBetween('lesson_date', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])
                ->whereDate('lesson_date', '<=', $today->toDateString())
                ->leftJoin('curricular_components', 'curricular_components.id', '=', 'lesson_records.curricular_component_id')
                ->orderBy('curricular_components.name')
                ->get(['lesson_date', 'curricular_component_id', 'curricular_components.name as component_name'])
                ->groupBy(fn (LessonRecord $record): string => $record->lesson_date->toDateString());
        }

        $rows = [];
        $summary = ['planned' => count($dates), 'attendance' => 0, 'pending' => 0];
        if ($viewContent) {
            $summary['content'] = 0;
        }
        foreach ($dates as $date) {
            $session = $sessions->get($date);
            $dayRecords = $records->get($date, collect());
            $future = $date > $today->toDateString();
            $missing = $session === null || ($viewContent && $dayRecords->isEmpty());
            $pending = $date < $today->toDateString() && $missing;
            $status = $future ? 'Previsto' : ($pending ? 'Pendente' : ($missing ? 'Em andamento' : 'Registrado'));
            $summary['attendance'] += (int) ($session !== null);
            $summary['pending'] += (int) $pending;
            $row = [
                'date' => $date, 'label' => Carbon::parse($date)->format('d/m/Y'),
                'attendance' => $session !== null,
                'present' => $session?->present_count, 'absent' => $session?->absent_count,
                'status' => $status, 'future' => $future,
            ];
            if ($viewContent) {
                $summary['content'] += (int) $dayRecords->isNotEmpty();
                $row['content'] = $dayRecords->isNotEmpty();
                $row['components'] = $polivalent ? [] : $dayRecords->map(
                    fn (LessonRecord $record): string => $record->component_name ?? 'Polivalente (sem componente)',
                )->unique()->values()->all();
            }
            $rows[] = $row;
        }

        return [
            'summary' => $summary, 'rows' => $rows,
            'outsideAttendance' => $sessions->keys()->diff($dates)->count(),
            'outsideContent' => $viewContent ? $records->keys()->diff($dates)->count() : null,
        ];
    }
}
