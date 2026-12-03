<?php

namespace App\Academics;

use App\Attendance\MonthlyAttendanceReport;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\SchoolClass;
use Illuminate\Support\Carbon;

final class ClassDiaryReport
{
    public function __construct(
        private readonly ClassDiary $diary,
        private readonly MonthlyAttendanceReport $attendance,
        private readonly LessonDiary $lessons,
    ) {}

    public function forPeriod(SchoolClass $class, AcademicPeriod $period, bool $viewContent, Carbon $today): array
    {
        $data = $this->diary->forPeriod($class, $period, $viewContent, $today);
        $year = $class->schoolYear;
        $from = max($period->starts_on->toDateString(), $year->start_date->toDateString());
        $until = min($period->ends_on->toDateString(), $year->end_date->toDateString());
        // Matrículas no período inteiro, inclusive quando ainda não há chamada.
        // Não inventar faltas para marcações ausentes ou datas futuras.
        $attendance = $this->attendance->forRange($class, $from, $until, $today);
        $students = $attendance['students']->map(fn (array $student): array => [
            'name' => $student['name'],
            'lessons' => $student['lessons'],
            ...$student['totals'],
            'unmarked' => $student['lessons'] - array_sum($student['totals']),
        ]);
        $data['students'] = $students;
        $data['sessions'] = $attendance['sessions']->count();
        if ($viewContent) {
            $data['lessons'] = $this->lessons->report($class, $period)
                ->filter(fn ($record): bool => $record->lesson_date->betweenIncluded($from, $until) && $record->lesson_date->lte($today))
                ->map(fn ($record): array => [
                    'date' => $record->lesson_date->format('d/m/Y'),
                    'component' => $record->component?->name ?? 'Polivalente (sem componente)',
                    'content' => $record->content,
                    'bncc' => implode(', ', $record->bncc_codes ?? []),
                ])->values();
        }

        return $data;
    }
}
