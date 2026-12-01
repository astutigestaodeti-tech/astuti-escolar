<?php

namespace App\Academics;

use App\Calendar\SchoolCalendar;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\WeeklyLessonSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class LessonForecast
{
    public const WEEKDAYS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(private readonly SchoolCalendar $calendar, private readonly CurriculumMatrices $matrices, private readonly AulasDoPeriodo $daily) {}

    public function matrix(SchoolClass $class): ?CurriculumMatrix
    {
        $code = AssessmentStage::classCode($class);
        if (! in_array(AssessmentStage::group($code), ['late', 'eja'], true) || ! isset(CurriculumMatrices::STAGES[$code])) {
            return null;
        }

        return $this->matrices->current($class->school_year_id, $code);
    }

    public function versions(SchoolClass $class): Collection
    {
        return WeeklyLessonSchedule::query()->where('school_class_id', $class->id)->orderBy('version')->get();
    }

    public function forPeriod(SchoolClass $class, ?string $component, AcademicPeriod $period): array
    {
        if ($period->school_year_id !== $class->school_year_id) {
            throw new InvalidArgumentException('Período de outro ano letivo.');
        }

        return $this->forRange($class, $component, $period->starts_on, $period->ends_on);
    }

    public function forRange(SchoolClass $class, ?string $component, Carbon $from, Carbon $until): array
    {
        return $this->fromSources($class, $component, $from, $until,
            $this->calendar->entries($class->school_year_id, $class->school_id), $this->versions($class),
            $this->matrix($class), SchoolClassCensus::query()->find($class->id));
    }

    /** Mesma previsão com fontes carregadas em lote, sem consultas por componente. */
    public function fromSources(SchoolClass $class, ?string $component, Carbon $from, Carbon $until, Collection $entries, Collection $versions, ?CurriculumMatrix $matrix, ?SchoolClassCensus $census, bool $explicitComponent = false): array
    {
        $year = $class->schoolYear;
        $from = $from->copy()->max($year->start_date);
        $until = $until->copy()->min($year->end_date);

        if (! $explicitComponent && $matrix === null && $versions->isEmpty()) {
            // Unidade diária, não aula por componente. Sem atribuir horas.
            $period = new AcademicPeriod(['starts_on' => $from, 'ends_on' => $until]);
            $dates = $this->daily->datas($year, $period, $entries, $census);

            return [
                'unit' => 'day', 'state' => 'known', 'dates' => array_fill_keys($dates, ['days' => 1]),
                'planned_days' => count($dates), 'planned_lessons' => null, 'minutes' => null, 'hours' => null,
            ];
        }

        if ($component === null) {
            throw new InvalidArgumentException('Informe o componente curricular.');
        }

        $byDate = $entries->groupBy(fn ($entry): string => $entry->date->toDateString());
        $rows = [];
        $lessons = 0;
        $minutes = 0;
        $unknown = $versions->isEmpty();
        for ($date = $from->copy(); $date->lte($until); $date->addDay()) {
            $key = $date->toDateString();
            $records = $byDate->get($key, collect());
            $kinds = $records->pluck('kind');
            if ($kinds->intersect(['holiday', 'recess', 'non_school_day'])->isNotEmpty()) {
                $rows[$key] = ['lessons' => 0, 'minutes' => 0, 'version' => null];

                continue;
            }
            // No conflito de dias extras, a configuração local é a mais específica.
            $extra = $records->where('kind', 'extra_school_day')->sortByDesc(fn ($entry): int => (int) ($entry->school_id !== null))->first();
            if ($extra !== null && $extra->follows_weekday === null) {
                $rows[$key] = ['lessons' => 0, 'minutes' => 0, 'version' => null];

                continue;
            }
            $version = $versions->last(fn (WeeklyLessonSchedule $item): bool => $item->starts_on->lte($date));
            $day = $extra?->follows_weekday ?? $date->dayOfWeekIso;
            $quantity = $version !== null && $version->ends_on->gte($date)
                ? ($version->weekly_counts[$component][$day - 1] ?? null) : null;
            if ($quantity === null) {
                $unknown = true;
                $rows[$key] = ['lessons' => null, 'minutes' => null, 'version' => null];

                continue;
            }
            $duration = $quantity * $version->lesson_minutes;
            $lessons += $quantity;
            $minutes += $duration;
            $rows[$key] = ['lessons' => $quantity, 'minutes' => $duration, 'version' => $version->version];
        }

        return [
            'unit' => 'lesson', 'state' => $unknown ? 'unknown' : 'known', 'dates' => $rows,
            'planned_days' => null, 'planned_lessons' => $unknown ? null : $lessons,
            'minutes' => $unknown ? null : $minutes, 'hours' => $unknown ? null : $minutes / 60,
        ];
    }
}
