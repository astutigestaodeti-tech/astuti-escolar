<?php

namespace App\Academics;

use App\Calendar\SchoolCalendar;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\WeeklyLessonSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class LessonReconciliation
{
    public function __construct(private readonly LessonForecast $forecast, private readonly SchoolCalendar $calendar, private readonly LessonDiary $diary) {}

    public function forClass(SchoolClass $class, AcademicPeriod $period, ?string $component, Carbon $cutoff): array
    {
        $sources = $this->sources(collect([$class]), $period, $cutoff);

        return $this->reconcile($sources[$class->id], $period, $component, $cutoff);
    }

    public function forSchool(School $school, AcademicPeriod $period, ?string $component, Carbon $cutoff): array
    {
        $classes = SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $period->school_year_id)
            ->where('status', 'active')->with('schoolYear')->orderBy('name')->get();

        return $this->selection($this->sources($classes, $period, $cutoff), $period, $component, $cutoff);
    }

    /** Soma as mesmas turmas e linhas que serão exibidas, sem outra consulta. */
    public function selection(array $sources, AcademicPeriod $period, ?string $component, Carbon $cutoff): array
    {
        $reports = [];
        foreach ($sources as $source) {
            if ($component === null ? $source['options'] === [] : isset($source['options'][$component])) {
                $reports[] = $this->reconcile($source, $period, $component, $cutoff);
            }
        }
        $collection = collect($reports);
        $annual = null;
        if ($component !== null && $collection->isNotEmpty()) {
            $annualMinutes = $collection->contains(fn (array $report): bool => $report['annual_minutes'] === null)
                ? null : $collection->sum('annual_minutes');
            $matrixHours = $collection->contains(fn (array $report): bool => $report['matrix_hours'] === null)
                ? null : $collection->sum('matrix_hours');
            $annual = [
                'planned_minutes' => $annualMinutes, 'matrix_hours' => $matrixHours,
                'difference' => $annualMinutes === null || $matrixHours === null ? null : $annualMinutes / 60 - $matrixHours,
            ];
        }

        return [
            'classes' => $reports, 'totals' => $this->totals($collection->pluck('totals'), $component !== null),
            'excluded' => count($sources) - count($reports), 'unit' => $component === null ? 'day' : 'lesson', 'annual' => $annual,
        ];
    }

    /** Carrega o ano em lote: inclui a data efetiva de reposições posteriores ao período. */
    public function sources(Collection $classes, AcademicPeriod $period, Carbon $cutoff): array
    {
        if ($classes->isEmpty()) {
            return [];
        }
        if ($classes->contains(fn (SchoolClass $class): bool => $class->school_year_id !== $period->school_year_id)) {
            throw new InvalidArgumentException('Período de outro ano letivo.');
        }
        $classes = new \Illuminate\Database\Eloquent\Collection($classes->all());
        $classes->loadMissing('schoolYear');
        $ids = $classes->pluck('id');
        $year = $period->school_year_id;
        $census = SchoolClassCensus::query()->whereIn('school_class_id', $ids)->get()->keyBy('school_class_id');
        $matrices = CurriculumMatrix::query()->where('school_year_id', $year)->orderByDesc('version')->get()->groupBy('inep_stage_code');
        $versions = WeeklyLessonSchedule::query()->whereIn('school_class_id', $ids)->orderBy('version')->get()->groupBy('school_class_id');
        $confirmations = LessonConfirmation::query()->whereIn('school_class_id', $ids)
            ->whereDate('lesson_date', '<=', $cutoff->toDateString())
            ->selectRaw('DISTINCT ON (school_class_id, curricular_component_id, lesson_date) school_class_id, curricular_component_id, lesson_date, given_count, not_given_count, not_given_reason, replacement_date, replacement_count, review_state, version')
            ->orderBy('school_class_id')->orderBy('curricular_component_id')->orderBy('lesson_date')->orderByDesc('version')
            ->get()->groupBy('school_class_id');
        // Somente identificadores/datas: não carregar conteúdo, nomes de docentes, motivos livres ou alunos.
        $records = LessonRecord::query()->whereIn('school_class_id', $ids)->whereNotNull('curricular_component_id')
            ->whereDate('lesson_date', '<=', $cutoff->toDateString())
            ->get(['school_class_id', 'curricular_component_id', 'lesson_date'])->groupBy('school_class_id');
        $assignments = ClassTeacherAssignment::query()->whereIn('school_class_id', $ids)->whereNotNull('curricular_component_id')
            ->distinct()->get(['school_class_id', 'curricular_component_id'])->groupBy('school_class_id');
        $names = CurricularComponent::query()->orderBy('display_order')->orderBy('name')->pluck('name', 'id');
        $calendars = [];
        foreach ($classes->pluck('school_id')->unique() as $schoolId) {
            $calendars[$schoolId] = $this->calendar->entries($year, $schoolId);
        }
        $sources = [];
        foreach ($classes as $class) {
            $classCensus = $census->get($class->id);
            $classVersions = $versions->get($class->id, collect());
            $classConfirmations = $confirmations->get($class->id, collect());
            $classRecords = $records->get($class->id, collect());
            $code = $classCensus?->inep_stage_code;
            $matrix = in_array(AssessmentStage::group($code), ['late', 'eja'], true) && isset(CurriculumMatrices::STAGES[$code])
                ? $matrices->get($code, collect())->first() : null;
            $componentIds = collect(array_column($matrix?->components ?? [], 'component_id'))
                ->merge($classVersions->flatMap(fn (WeeklyLessonSchedule $version): array => array_keys($version->weekly_counts)))
                ->merge($classConfirmations->pluck('curricular_component_id'))
                ->merge($classRecords->pluck('curricular_component_id'))
                ->merge($assignments->get($class->id, collect())->pluck('curricular_component_id'))->unique();
            $options = $this->diary->polivalentFromCensus($class, $classCensus) ? [] : $names->only($componentIds->all())->all();
            $sources[$class->id] = [
                'class' => $class, 'census' => $classCensus, 'matrix' => $matrix, 'versions' => $classVersions,
                'confirmations' => $classConfirmations, 'records' => $classRecords, 'options' => $options,
                'calendar' => $calendars[$class->school_id],
            ];
        }

        return $sources;
    }

    public function reconcile(array $source, AcademicPeriod $period, ?string $component, Carbon $cutoff): array
    {
        $class = $source['class'];
        if ($class->school_year_id !== $period->school_year_id || ($component === null ? $source['options'] !== [] : ! isset($source['options'][$component]))) {
            throw new InvalidArgumentException('Componente ou período não pertence à seleção.');
        }
        $year = $class->schoolYear;
        $unit = $component === null ? 'day' : 'lesson';
        $plan = $this->forecast->fromSources($class, $component, $period->starts_on, $period->ends_on,
            $source['calendar'], $component === null ? collect() : $source['versions'], $component === null ? null : $source['matrix'], $source['census'], $component !== null);
        $confirmed = $source['confirmations']->where('curricular_component_id', $component)->keyBy(fn ($row) => $row->lesson_date->toDateString());
        $compensations = $confirmed->filter(fn ($row) => $row->review_state === 'confirmed' && $row->replacement_date !== null)
            ->keyBy(fn ($row) => $row->replacement_date->toDateString());
        $legacy = $source['records']->where('curricular_component_id', $component)->keyBy(fn ($row) => $row->lesson_date->toDateString());
        $rows = [];
        $omittedDates = 0;
        $from = $period->starts_on->copy()->max($year->start_date);
        $until = $period->ends_on->copy()->min($year->end_date);
        for ($date = $from->copy(); $date->lte($until); $date->addDay()) {
            $key = $date->toDateString();
            $forecast = $plan['dates'][$key] ?? [];
            if ($unit === 'day') {
                if (isset($forecast['days'])) {
                    $rows[] = ['date' => $key, 'planned_days' => 1, 'state' => 'Unidade diária'];
                } else {
                    $omittedDates++;
                }

                continue;
            }
            $row = $confirmed->get($key);
            $compensation = $compensations->get($key);
            $planned = $forecast['lessons'] ?? null;
            $hasLegacy = $legacy->has($key);
            // Somente zeros conhecidos sem registro são omitidos. Previsão
            // desconhecida, legado, confirmação zero e compensação continuam visíveis.
            if ($planned === 0 && $row === null && $compensation === null && ! $hasLegacy) {
                $omittedDates++;

                continue;
            }
            $given = $row?->given_count ?? 0;
            $notGiven = $row?->not_given_count ?? 0;
            $replacement = $row?->replacement_count ?? 0;
            $regular = $given - $replacement;
            $review = $row?->review_state === 'pending';
            $effective = $row !== null && ! $review;
            $covered = $regular + $notGiven;
            $unconfirmed = $planned === null ? null : max(0, $planned - $covered);
            $version = $source['versions']->last(fn (WeeklyLessonSchedule $item): bool => $item->starts_on->lte($date));
            $duration = $version !== null && $version->ends_on->gte($date) ? $version->lesson_minutes : null;
            $future = $date->gt($cutoff);
            $today = $date->isSameDay($cutoff);
            $rows[] = [
                'date' => $key, 'planned' => $planned, 'planned_minutes' => $forecast['minutes'] ?? null,
                'confirmation_version' => $row?->version, 'legacy_without_confirmation' => $hasLegacy && $row === null,
                'given' => $effective ? $given : 0, 'given_minutes' => $effective && $given > 0 ? ($duration === null ? null : $given * $duration) : 0,
                'not_given' => $effective ? $notGiven : 0, 'reason' => $effective && $notGiven > 0 ? $row->not_given_reason : null,
                'replacement' => $effective ? $replacement : 0,
                'extra' => $effective && $regular > 0 ? ($planned === null ? null : max(0, $regular - $planned)) : 0,
                'unclassified_given' => $effective && $planned === null ? $regular : 0,
                'compensated' => $compensation?->replacement_count ?? 0,
                'compensated_on' => $compensation?->lesson_date->toDateString(),
                'replacement_date' => $row?->replacement_date?->toDateString(),
                'pending_confirmation' => ! $future && ! $today ? $unconfirmed : 0,
                'pending_today' => $today ? $unconfirmed : 0,
                'future_planned' => $future ? $planned : 0,
                'pending_review_given' => $review ? $given : 0,
                'pending_review_not_given' => $review ? $notGiven : 0,
                'pending_review_reason' => $review && $notGiven > 0 ? $row->not_given_reason : null,
                'pending_review' => $review ? 1 : 0,
                'unknown_confirmation_days' => ! $future && $planned === null && $row === null ? 1 : 0,
                'state' => $future ? 'Previsto' : ($review ? 'A conferir' : ($row === null ? ($planned === 0 && ! $hasLegacy ? 'Sem previsão' : 'Não confirmado') : ($unconfirmed > 0 ? 'Confirmação parcial' : 'Confirmado'))),
            ];
        }
        $totals = $this->totals(collect($rows), $component !== null);
        if ($component !== null && $plan['state'] === 'unknown') {
            $totals['planned'] = $totals['planned_minutes'] = null;
        }
        $matrixHours = $component === null ? null : (collect($source['matrix']?->components ?? [])->firstWhere('component_id', $component)['hours'] ?? null);
        $annual = $component === null ? null : $this->forecast->fromSources($class, $component, $year->start_date, $year->end_date,
            $source['calendar'], $source['versions'], $source['matrix'], $source['census'], true)['minutes'];

        return [
            'class_id' => $class->id, 'class_name' => $class->name, 'unit' => $unit, 'rows' => $rows, 'totals' => $totals, 'omitted_dates' => $omittedDates,
            'matrix_hours' => $matrixHours, 'matrix_version' => $source['matrix']?->version, 'annual_minutes' => $annual,
            'annual_difference' => $matrixHours === null || $annual === null ? null : $annual / 60 - (float) $matrixHours,
        ];
    }

    /** Nulo propaga desconhecido; subtotais de motivos são subconjuntos, não somas adicionais. */
    public function totals(Collection $rows, bool $component): array
    {
        if (! $component) {
            return ['planned_days' => $rows->sum('planned_days')];
        }
        $totals = [];
        foreach (['planned', 'planned_minutes', 'given', 'given_minutes', 'not_given', 'replacement', 'extra', 'unclassified_given', 'compensated',
            'pending_confirmation', 'pending_today', 'future_planned', 'pending_review_given', 'pending_review_not_given', 'pending_review', 'unknown_confirmation_days'] as $key) {
            $totals[$key] = $rows->contains(fn (array $row): bool => $row[$key] === null) ? null : $rows->sum($key);
        }
        $totals['reasons'] = [];
        foreach (LessonConfirmation::REASONS as $code => $label) {
            $totals['reasons'][$code] = $rows->sum(fn (array $row): int => isset($row['reasons']) ? $row['reasons'][$code] : (($row['reason'] ?? null) === $code ? $row['not_given'] : 0));
        }

        return $totals;
    }
}
