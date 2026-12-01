<?php

namespace App\Http\Controllers;

use App\Academics\LessonReconciliation;
use App\Academics\LessonReconciliationAccess;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LessonReconciliationController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma): Response
    {
        return $this->render($request, $escola, $turma);
    }

    public function report(Request $request, string $municipio, string $escola, string $turma): Response
    {
        return $this->render($request, $escola, $turma, true);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->render($request, $escola, null);
    }

    public function schoolReport(Request $request, string $municipio, string $escola): Response
    {
        return $this->render($request, $escola, null, true);
    }

    private function render(Request $request, string $schoolId, ?string $classId, bool $print = false): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        $access = app(LessonReconciliationAccess::class);
        $schoolAccess = $access->school($request->user(), $municipality, $school);
        abort_if($classId === null && ! $schoolAccess, 403);
        $class = $classId === null ? null : SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($classId);
        $allowed = $class === null ? ($schoolAccess ? null : []) : $access->components($request->user(), $municipality, $school, $class);
        abort_if($allowed === [], 403);
        $input = $request->validate(['ano' => ['nullable', 'uuid'], 'periodo' => ['nullable', 'uuid'], 'componente' => ['nullable', 'string', 'max:36']]);
        $years = $class !== null ? collect([$class->schoolYear]) : SchoolYear::query()->orderByDesc('year')->get();
        $year = isset($input['ano']) ? $years->firstWhere('id', $input['ano']) : ($years->firstWhere('status', 'active') ?? $years->first());
        abort_if(isset($input['ano']) && $year === null, 404);
        $periods = $year === null ? collect() : AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->get();
        $period = isset($input['periodo']) ? $periods->firstWhere('id', $input['periodo']) : ($periods->first(fn ($item) => today()->betweenIncluded($item->starts_on, $item->ends_on)) ?? $periods->first());
        abort_if(isset($input['periodo']) && $period === null, 404);
        $service = app(LessonReconciliation::class);
        $cutoff = today();
        $options = [];
        $daily = false;
        $component = null;
        $data = null;
        if ($period !== null) {
            $classes = $class !== null ? collect([$class]) : SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
                ->where('status', 'active')->with('schoolYear')->orderBy('name')->get();
            $sources = $service->sources($classes, $period, $cutoff);
            foreach ($sources as $source) {
                $daily = $daily || $source['options'] === [];
                $options += $source['options'];
            }
            if ($allowed !== null) {
                $options = array_intersect_key($options, array_flip(array_filter($allowed)));
                $daily = $daily && in_array(null, $allowed, true);
            }
            if (isset($input['componente']) && $input['componente'] !== 'dia') {
                abort_unless(isset($options[$input['componente']]), 403);
                $component = $input['componente'];
            } elseif (($input['componente'] ?? null) === 'dia') {
                abort_unless($daily, 403);
            } else {
                $component = array_key_first($options);
            }
            abort_if($component === null && ! $daily && $class !== null, 403);
            $reports = [];
            foreach ($sources as $source) {
                if ($component === null ? $source['options'] === [] : isset($source['options'][$component])) {
                    $reports[] = $service->reconcile($source, $period, $component, $cutoff);
                }
            }
            $data = ['classes' => $reports, 'totals' => $service->totals(collect($reports)->pluck('totals'), $component !== null),
                'unit' => $component === null ? 'day' : 'lesson', 'excluded' => count($sources) - count($reports)];
        }
        $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
        if ($class !== null) {
            $params['turma'] = $class->id;
        }
        $indexRoute = $class === null ? 'school.lesson-reconciliation.index' : 'school.classes.lesson-reconciliation.index';
        $reportRoute = $class === null ? 'school.lesson-reconciliation.report' : 'school.classes.lesson-reconciliation.report';

        return response()->view('classes.lesson-reconciliation', compact('municipality', 'school', 'class', 'years', 'year', 'periods', 'period', 'options', 'daily', 'component', 'data', 'cutoff', 'params', 'indexRoute', 'reportRoute', 'print', 'schoolAccess'))
            ->header('Cache-Control', 'private, no-store');
    }
}
