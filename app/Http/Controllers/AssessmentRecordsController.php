<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentLaunchWindows;
use App\Academics\AssessmentProvenance;
use App\Academics\AssessmentRecordsService;
use App\Academics\AssessmentStage;
use App\Academics\DiaryCalendar;
use App\Academics\EnrollmentAcademicPath;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class AssessmentRecordsController extends Controller
{
    private function scope(Request $request, string $escola, string $aluno, string $matricula): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        abort_unless(Gate::allows('view', [$school, $municipality])
            || app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school), 403);
        $enrollment = StudentEnrollment::query()->where('student_id', $aluno)->where('school_id', $escola)
            ->where('status', 'active')->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->with(['schoolClass', 'schoolYear', 'student'])->findOrFail($matricula);
        abort_unless(app(LessonAccess::class)->canViewReport($request->user(), $municipality, $school, $enrollment), 403);

        return [$municipality, $school, $enrollment];
    }

    public function index(Request $request, string $municipio, string $escola, string $aluno, string $matricula, AssessmentCalculation $calculation): Response
    {
        [$municipality, $school, $enrollment] = $this->scope($request, $escola, $aluno, $matricula);
        $class = $enrollment->schoolClass;
        $year = $enrollment->schoolYear;
        $periods = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->get();
        $selected = $request->validate(['periodo' => ['nullable', 'uuid']]);
        $period = isset($selected['periodo']) ? $periods->firstWhere('id', $selected['periodo']) : ($periods->first(fn (AcademicPeriod $item): bool => today()->betweenIncluded($item->starts_on, $item->ends_on)) ?? $periods->first());
        abort_if($period === null, 404);
        $code = AssessmentStage::classCode($class);
        $policy = $calculation->forEnrollment($calculation->policies($year->id), $code, $enrollment);
        $window = app(AssessmentLaunchWindows::class)->resolve($period, $school->id, AssessmentStage::forEnrollment($code, $enrollment));
        $roles = app(AssessmentRecordsService::class)->roles($request, $municipality->id, $school->id);
        $date = today()->min($period->ends_on);
        $state = app(DiaryCalendar::class)->state($class, $date);
        $available = $state['dateAllowed'] && $date->gte($period->starts_on) && ! $state['yearClosed'];
        $canAuthor = $available && ! $window['closed'] && app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date);
        $canReview = $available && in_array('school_coordinator', $roles, true);
        $canIntake = $available && in_array('school_secretary', $roles, true);
        $canDecide = $available && in_array('school_director', $roles, true);
        $opinions = app(EnrollmentAcademicPath::class)->scope(DescriptiveAssessment::query(), collect([$enrollment->id]))
            ->where('academic_period_id', $period->id)->orderByDesc('revision')->get();
        $external = app(AssessmentProvenance::class)->external($enrollment, collect([$period]));
        $components = CurricularComponent::query()->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $external->pluck('curricular_component_id')))
            ->orderBy('display_order')->orderBy('name')->get()->keyBy('id');
        $hasOpinion = AssessmentProvenance::hasOpinion($policy);

        return response()->view('academics.assessment-records', compact('municipality', 'school', 'enrollment', 'class', 'year', 'periods', 'period',
            'policy', 'canAuthor', 'canReview', 'canIntake', 'canDecide', 'opinions', 'external', 'components', 'hasOpinion', 'state', 'window'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno, string $matricula, AssessmentCalculation $calculation): RedirectResponse
    {
        [$municipality, $school, $enrollment] = $this->scope($request, $escola, $aluno, $matricula);
        $data = app(AssessmentRecordsService::class)->store($request, $municipality, $school, $enrollment, $calculation);

        return redirect()->route('school.students.assessment-records.index', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $aluno,
            'matricula' => $matricula, 'periodo' => $data['periodo'],
        ])->with('status', 'Registro salvo com autoria e proveniência preservadas.');
    }
}
