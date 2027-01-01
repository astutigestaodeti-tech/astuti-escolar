<?php

namespace App\Academics;

use App\Attendance\MonthlyAttendanceReport;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\SchoolClass;
use Illuminate\Support\Carbon;

final class ClassDiaryReport
{
    public const POLIVALENTE = 'polivalente';

    public function __construct(
        private readonly ClassDiary $diary,
        private readonly MonthlyAttendanceReport $attendance,
        private readonly LessonDiary $lessons,
        private readonly LessonTeachers $teachers,
    ) {}

    /**
     * @param  array{componente?: ?string}  $options  componente: id do componente, "polivalente" ou nulo para todos
     */
    public function forPeriod(SchoolClass $class, AcademicPeriod $period, bool $viewContent, Carbon $today, array $options = []): array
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
        $data['grid'] = $this->grid($attendance);
        $assignments = $this->teachers->forClass($class, $from, $until);
        $data['teachers'] = $this->teachers->summary($assignments);
        if ($viewContent) {
            $component = $options['componente'] ?? null;
            $data['lessons'] = $this->lessons->report($class, $period)
                ->filter(fn ($record): bool => $record->lesson_date->betweenIncluded($from, $until) && $record->lesson_date->lte($today))
                ->filter(fn ($record): bool => $component === null
                    || ($component === self::POLIVALENTE ? $record->curricular_component_id === null : $record->curricular_component_id === $component))
                ->map(fn ($record): array => [
                    'date' => $record->lesson_date->format('d/m/Y'),
                    'component' => $record->component?->name ?? 'Polivalente (sem componente)',
                    'teacher' => $this->teachers->assignmentFor($assignments, $record->curricular_component_id, $record->lesson_date)?->staffMember?->full_name,
                    'content' => $record->content,
                    'bncc' => implode(', ', $record->bncc_codes ?? []),
                ])->values();
        }

        return $data;
    }

    /** Grade do diário: um bloco por mês, com os dias de chamada e a marcação de cada aluno. */
    private function grid(array $attendance): array
    {
        $months = $attendance['sessions']
            ->groupBy(fn ($session): string => $session->attendance_date->format('Y-m'))
            ->map(fn ($sessions): array => [
                'label' => ucfirst($sessions->first()->attendance_date->locale('pt_BR')->translatedFormat('F')).' de '.$sessions->first()->attendance_date->format('Y'),
                'sessions' => $sessions->map(fn ($session): array => ['id' => $session->id, 'day' => $session->attendance_date->format('d')])->values()->all(),
            ])->values()->all();
        $rows = $attendance['students']->map(fn (array $student): array => [
            'name' => $student['name'],
            'marks' => $student['marks'],
            'outside' => $student['outside'],
            'totals' => $student['totals'],
            'ended' => $student['endedAt'] === null ? null : $student['endedLabel'].' em '.$student['endedAt']->format('d/m/Y'),
        ])->values()->all();

        return ['months' => $months, 'rows' => $rows];
    }
}
