<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentLaunchWindows;
use App\Academics\AssessmentStage;
use App\Academics\GradeAccess;
use App\Academics\PedagogicalAccess;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AssessmentLaunchWindowsController extends Controller
{
    public function index(Request $request, string $municipio, string $ano): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless(app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality), 403);

        return $this->screen($request, $ano, null, true);
    }

    public function school(Request $request, string $municipio, string $escola, string $ano): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $actor = $request->user();
        $grades = app(GradeAccess::class);
        abort_unless($grades->isMunicipalManager($actor, $municipality)
            || app(PedagogicalAccess::class)->directs($actor, $municipality, $school)
            || $grades->assignedClassIds($actor, $municipality, $school) !== [], 403);

        return $this->screen($request, $ano, $school, false);
    }

    private function screen(Request $request, string $ano, ?School $school, bool $canEdit): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $year = SchoolYear::query()->findOrFail($ano);
        $periods = AcademicPeriod::query()->where('school_year_id', $ano)->orderBy('number')->get();
        $stages = ['' => 'Todas as etapas', ...AssessmentStage::GROUPS];
        $schools = School::query()->where('status', 'active')->when($school !== null, fn ($q) => $q->whereKey($school->id))
            ->orderBy('name')->get(['id', 'name'])->keyBy('id');
        $heads = DB::connection('tenant')->table(AssessmentLaunchWindows::TABLE)->where('school_year_id', $ano)
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $schools->keys()))
            ->selectRaw('DISTINCT ON (academic_period_id, school_id, stage_group) *')
            ->orderBy('academic_period_id')->orderBy('school_id')->orderBy('stage_group')->orderByDesc('revision')->get();
        $scope = $request->validate(['escola' => ['nullable', 'uuid'], 'periodo' => ['nullable', 'uuid'], 'etapa' => ['nullable', Rule::in(array_keys(AssessmentStage::GROUPS))]]);
        $selectedSchool = $school?->id ?? ($scope['escola'] ?? null);
        abort_if($selectedSchool !== null && ! $schools->has($selectedSchool), 404);
        $selectedPeriod = isset($scope['periodo']) ? $periods->firstWhere('id', $scope['periodo']) : $periods->first();
        abort_if(isset($scope['periodo']) && $selectedPeriod === null, 404);
        $selectedStage = $scope['etapa'] ?? null;
        $current = $heads->first(fn ($head) => $head->academic_period_id === $selectedPeriod?->id
            && $head->school_id === $selectedSchool && $head->stage_group === $selectedStage);
        $network = $heads->whereNull('school_id');
        $exceptions = $heads->whereNotNull('school_id');
        $canEdit = $canEdit && $year->status !== 'completed';

        return response()->view('academics.launch-windows', compact('municipality', 'year', 'school', 'schools', 'periods',
            'stages', 'selectedSchool', 'selectedPeriod', 'selectedStage', 'current', 'network', 'exceptions', 'canEdit'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $ano, AssessmentLaunchWindows $windows): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless(app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality), 403);
        $data = $request->validate([
            'escola' => ['nullable', 'uuid'], 'periodo' => ['required', 'uuid'],
            'etapa' => ['nullable', Rule::in(array_keys(AssessmentStage::GROUPS))],
            'opens_on' => ['required', 'date_format:Y-m-d'], 'closes_on' => ['required', 'date_format:Y-m-d'],
            'revision' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $params = ['municipio' => $municipio, 'ano' => $ano, 'escola' => $data['escola'] ?? null,
            'periodo' => $data['periodo'], 'etapa' => $data['etapa'] ?? null];
        try {
            $windows->save($request, $municipality, $ano, $data);
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return redirect()->route('academic.launch-windows.index', $params, 303)->withErrors($exception->errors());
        }

        return redirect()->route('academic.launch-windows.index', $params, 303)->with('status', 'Janela registrada com histórico e auditoria.');
    }
}
