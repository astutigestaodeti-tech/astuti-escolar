<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentStage;
use App\Academics\PedagogicalAccess;
use App\Academics\SchoolYearReference;
use App\Attendance\AttendanceConferenceAccess;
use App\Attendance\DailyAttendancePath;
use App\Attendance\DailyAttendanceReconciliation;
use App\Auth\SchoolAccess;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AttendanceConsolidatedController extends Controller
{
    public function network(Request $request, string $municipio): Response
    {
        return $this->render($request, null, null);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->render($request, $escola, null);
    }

    public function classroom(Request $request, string $municipio, string $escola, string $turma): Response
    {
        return $this->render($request, $escola, $turma);
    }

    private function render(Request $request, ?string $schoolId, ?string $classId): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $actor = $request->user();
        $access = app(AttendanceConferenceAccess::class);
        $school = $schoolId === null ? null : School::query()->where('status', 'active')->findOrFail($schoolId);
        abort_if($school !== null && ! app(SchoolAccess::class)->maySeeSchool($actor, $municipality, $school->id)
            && ! app(PedagogicalAccess::class)->directs($actor, $municipality, $school), 403);
        $class = $classId === null ? null : SchoolClass::query()->where('school_id', $schoolId)->where('status', 'active')->with('schoolYear')->findOrFail($classId);
        abort_unless(match (true) {
            $class !== null => $access->classroom($actor, $municipality, $school, $class),
            $school !== null => $access->school($actor, $municipality, $school),
            default => $access->network($actor, $municipality),
        }, 403);

        $stages = [...AssessmentStage::GROUPS, 'unknown' => 'Etapa não informada ou não classificada'];
        $input = $request->validate([
            'ano' => ['nullable', 'uuid'],
            'periodo' => ['nullable', Rule::in(['mes', 'bimestre', 'ano'])],
            'mes' => ['nullable', 'date_format:Y-m'],
            'bimestre' => ['nullable', 'integer', 'between:1,4'],
            'escola_id' => ['nullable', 'uuid'],
            'turma_id' => ['nullable', 'uuid'],
            'etapa' => ['nullable', Rule::in(array_keys($stages))],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $print = $request->boolean('imprimir');
        $years = $class !== null ? collect([$class->schoolYear]) : SchoolYear::query()->orderByDesc('year')->get();
        $reference = SchoolYearReference::select($years, $input['ano'] ?? null, $class?->schoolYear);
        $year = $reference->year;
        $schools = $school !== null ? collect([$school]) : School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $selectedSchool = $input['escola_id'] ?? $schoolId;
        abort_if($selectedSchool !== null && ! $schools->contains('id', $selectedSchool), 404);
        $classOptions = $class !== null ? collect([$class]) : ($year === null ? collect() : SchoolClass::query()
            ->whereIn('school_id', $schools->pluck('id'))->where('school_year_id', $year->id)
            ->where('status', 'active')->orderBy('name')->orderBy('id')->get());
        $selectedClass = $input['turma_id'] ?? $classId;
        $classes = $classOptions->filter(fn (SchoolClass $item): bool => $selectedSchool === null || $item->school_id === $selectedSchool)->values();
        abort_if($selectedClass !== null && ! $classes->contains('id', $selectedClass), 404);
        if ($selectedClass !== null) {
            $classes = $classes->where('id', $selectedClass)->values();
        }

        $periodType = $input['periodo'] ?? 'mes';
        $stage = $input['etapa'] ?? null;
        $cutoff = today();
        $month = $from = $until = null;
        $bimester = null;
        $periods = collect();
        $periodLabel = 'Sem calendário';
        $reports = [];
        // Uma rota de turma, com autorização nominal já existente, é o único
        // lugar que carrega nomes. A impressão e a rede nunca solicitam nomes.
        $nominal = ! $print && $class !== null && $access->nominal($actor, $municipality, $school, $class);
        if ($year !== null && $year->start_date !== null && $year->end_date !== null) {
            $first = $year->start_date->copy()->startOfMonth();
            $last = $year->end_date->copy()->startOfMonth();
            $month = isset($input['mes']) ? Carbon::parse($input['mes'].'-01') : today()->startOfMonth()->max($first)->min($last);
            $periods = AcademicPeriod::query()->where('school_year_id', $year->id)->where('kind', 'bimestre')->orderBy('number')->get();
            $bimester = isset($input['bimestre']) ? $periods->firstWhere('number', (int) $input['bimestre'])
                : ($periods->first(fn (AcademicPeriod $item): bool => $cutoff->betweenIncluded($item->starts_on, $item->ends_on)) ?? $periods->first());
            if ($periodType === 'mes') {
                abort_unless($month->betweenIncluded($first, $last), 422);
                $from = $month->copy()->max($year->start_date);
                $until = $month->copy()->endOfMonth()->min($year->end_date);
                $periodLabel = $month->format('m/Y');
            } elseif ($periodType === 'bimestre') {
                if ($bimester === null) {
                    throw ValidationException::withMessages(['bimestre' => 'Não há bimestre cadastrado para esta seleção.']);
                }
                $from = $bimester->starts_on->copy()->max($year->start_date);
                $until = $bimester->ends_on->copy()->min($year->end_date);
                $periodLabel = $bimester->number.'º bimestre';
            } else {
                $from = $year->start_date->copy();
                $until = $year->end_date->copy();
                $periodLabel = 'Ano letivo';
            }
            $reports = app(DailyAttendanceReconciliation::class)->forClasses($classes, $year, $from, $until, $cutoff, $nominal, $stage, $selectedClass !== null);
        }
        $totals = DailyAttendanceReconciliation::aggregate($reports);
        $rows = [];
        $byClass = $selectedSchool !== null || $selectedClass !== null;
        if ($byClass) {
            foreach ($reports as $report) {
                $rows[] = ['id' => $report['class_id'], 'school_id' => $report['school_id'], 'name' => $report['class_name'], 'totals' => $report['totals']];
            }
        } else {
            $grouped = collect($reports)->groupBy('school_id');
            foreach ($schools as $unit) {
                $group = $grouped->get($unit->id, collect());
                if ($stage === null || $group->isNotEmpty()) {
                    $rows[] = ['id' => $unit->id, 'school_id' => $unit->id, 'name' => $unit->name, 'totals' => DailyAttendanceReconciliation::aggregate($group->all())];
                }
            }
        }

        $days = $selectedClass !== null ? ($reports[$selectedClass]['days'] ?? []) : [];
        $detail = $nominal ? ($reports[$classId] ?? null) : null;
        if ($detail !== null && $detail['links'] !== []) {
            $paths = app(DailyAttendancePath::class)->forConference($actor, $municipality, $school, $class, $year, collect(array_keys($detail['links'])));
            foreach ($detail['links'] as $id => &$link) {
                $link['annual_path'] = $paths[$id] ?? ['state' => 'pending', 'present' => null, 'marks' => null, 'origin_present' => null, 'origin_marks' => null, 'percentage' => null];
            }
            unset($link);
        }
        $params = ['municipio' => $municipality->slug];
        if ($schoolId !== null) {
            $params['escola'] = $schoolId;
        }
        if ($classId !== null) {
            $params['turma'] = $classId;
        }
        $indexRoute = match (true) {
            $class !== null => 'school.classes.attendance-conference.consolidated',
            $school !== null => 'school.attendance-conference.consolidated',
            default => 'attendance-conference.consolidated',
        };
        $selection = array_filter(['ano' => $year?->id, 'periodo' => $periodType, 'mes' => $month?->format('Y-m'),
            'bimestre' => $bimester?->number, 'escola_id' => $schoolId === null ? $selectedSchool : null,
            'turma_id' => $classId === null ? $selectedClass : null, 'etapa' => $stage], fn ($value): bool => $value !== null);
        $scopeName = ($selectedClass === null ? null : $classOptions->firstWhere('id', $selectedClass)?->name)
            ?? ($selectedSchool === null ? null : $schools->firstWhere('id', $selectedSchool)?->name) ?? 'Rede municipal';

        return response()->view($print ? 'classes.attendance-consolidated-print' : 'classes.attendance-consolidated', compact('municipality', 'school', 'class', 'years', 'year', 'reference',
            'schools', 'classOptions', 'selectedSchool', 'selectedClass', 'stages', 'stage', 'periodType', 'periods', 'periodLabel', 'bimester',
            'month', 'from', 'until', 'cutoff', 'totals', 'rows', 'byClass', 'days', 'detail', 'params', 'indexRoute', 'selection', 'scopeName', 'print'))
            ->header('Cache-Control', 'private, no-store');
    }
}
