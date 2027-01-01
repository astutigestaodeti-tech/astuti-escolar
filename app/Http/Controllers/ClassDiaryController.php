<?php

namespace App\Http\Controllers;

use App\Academics\ClassDiary;
use App\Academics\ClassDiaryReport;
use App\Academics\DiaryCalendar;
use App\Academics\LessonAccess;
use App\Academics\LessonDiary;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ClassDiaryController extends Controller
{
    /** Como a presença aparece na grade impressa do diário; falta e falta justificada não mudam. */
    public const PRESENCA = [
        'bolinha' => '•',
        'ponto' => '.',
        'p' => 'P',
        'c' => 'C',
    ];

    public function index(Request $request, string $municipio, string $escola, string $turma, ClassDiary $diary, LessonAccess $access, DiaryCalendar $calendar): Response
    {
        [$municipality, $school, $class, $periods, $period] = $this->context($request, $escola, $turma);
        $today = today();

        $permissions = $access->forClass($request->user(), $municipality, $school, $class, $today);
        $viewContent = $permissions['view'];
        $data = $period === null ? null : $diary->forPeriod($class, $period, $viewContent, $today);
        $yearClosed = ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists();
        $periodClosed = $period?->closed_at !== null;
        $inSelectedPeriod = $period !== null && $today->betweenIncluded($period->starts_on, $period->ends_on);
        $verified = app(TwoFactorSession::class)->isVerified($request, $request->user());
        $recent = app(TwoFactorSession::class)->isRecentlyVerified($request, $request->user());
        $canWriteToday = $inSelectedPeriod && $verified && $calendar->allowsWrite([
            'dateAllowed' => $calendar->dateAllowed($class->schoolYear, $today),
            'yearClosed' => $yearClosed, 'periodClosed' => $periodClosed,
        ], $permissions);
        $canAttendance = $canWriteToday && (! $periodClosed || $recent);
        $viewGrades = $access->canViewGrades($request->user(), $municipality, $school, $class);
        $hasComponent = ($viewContent || $viewGrades) && CurricularComponent::query()->where('active', true)->exists();
        $canContent = $viewContent && $canWriteToday && (! $permissions['director'] || $recent)
            && ($hasComponent || app(LessonDiary::class)->polivalent($class));
        $canGrades = $viewGrades && $period !== null && $hasComponent && $verified
            && (! $periodClosed || $recent) && $calendar->allowsWrite([
                'dateAllowed' => true, 'yearClosed' => $yearClosed, 'periodClosed' => $periodClosed,
            ], $access->forGrades($request->user(), $municipality, $school, $class));

        return response()->view('classes.diary', compact(
            'municipality', 'school', 'class', 'periods', 'period', 'data', 'viewContent', 'viewGrades',
            'yearClosed', 'periodClosed', 'inSelectedPeriod', 'canAttendance', 'canContent', 'canGrades',
        ))->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request, string $municipio, string $escola, string $turma, ClassDiaryReport $report, LessonAccess $access): Response
    {
        [$municipality, $school, $class, $periods, $period] = $this->context($request, $escola, $turma);
        abort_if($period === null, 404);
        $viewContent = $access->forClass($request->user(), $municipality, $school, $class)['view'];
        $yearClosed = ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists();
        $options = $request->validate([
            'componente' => ['nullable', 'string', 'max:36'],
            'presenca' => ['nullable', 'in:'.implode(',', array_keys(self::PRESENCA))],
            'grade' => ['nullable', 'in:0,1'],
            'observacoes' => ['nullable', 'string', 'max:600'],
        ]);
        $components = $viewContent
            ? CurricularComponent::query()->where('active', true)->orderBy('name')->get(['id', 'name'])
            : collect();
        $component = $options['componente'] ?? null;
        abort_if($component !== null && $component !== ClassDiaryReport::POLIVALENTE && ! $components->contains('id', $component), 404);
        $data = $report->forPeriod($class, $period, $viewContent, today(), ['componente' => $component]);
        $presenca = $options['presenca'] ?? 'bolinha';
        $symbol = self::PRESENCA[$presenca];
        $showGrid = ($options['grade'] ?? '1') === '1';
        $observacoes = trim((string) ($options['observacoes'] ?? ''));
        $componentName = $component === null ? null
            : ($component === ClassDiaryReport::POLIVALENTE ? 'Polivalente (sem componente)' : $components->firstWhere('id', $component)?->name);
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get();

        return response()->view('classes.diary-report', compact(
            'municipality', 'school', 'class', 'period', 'periods', 'viewContent', 'yearClosed', 'data',
            'components', 'component', 'componentName', 'presenca', 'symbol', 'showGrid', 'observacoes',
        ))->header('Cache-Control', 'private, no-store');
    }

    private function context(Request $request, string $escola, string $turma): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('view', [$school, $municipality]);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($turma);
        $selection = $request->validate(['periodo' => ['nullable', 'uuid']]);
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get();
        $period = isset($selection['periodo']) ? $periods->firstWhere('id', $selection['periodo'])
            : ($periods->first(fn ($p) => today()->betweenIncluded($p->starts_on, $p->ends_on)) ?? $periods->first());
        abort_if(isset($selection['periodo']) && $period === null, 404);

        return [$municipality, $school, $class, $periods, $period];
    }
}
