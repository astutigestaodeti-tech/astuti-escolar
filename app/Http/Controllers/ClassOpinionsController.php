<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentLaunchWindows;
use App\Academics\AssessmentProvenance;
use App\Academics\AssessmentRecordsService;
use App\Academics\AssessmentStage;
use App\Academics\ClassOpinionProgress;
use App\Academics\DiaryCalendar;
use App\Academics\EnrollmentAcademicPath;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Auth\SchoolAccess;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ClassOpinionsController extends Controller
{
    public function select(Request $request, string $municipio, string $escola, GradeAccess $grades): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $actor = $request->user();
        $management = app(PedagogicalAccess::class)->directs($actor, $municipality, $school)
            || $grades->isMunicipalManager($actor, $municipality);
        $assigned = $management ? [] : $grades->assignedClassIds($actor, $municipality, $school);
        abort_unless($management || $assigned !== [], 403);
        $classes = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')
            ->when(! $management, fn ($query) => $query->whereIn('id', $assigned))
            ->whereHas('schoolYear')->with('schoolYear')->orderBy('name')->get();

        $groups = app(ClassOpinionProgress::class)->summarize($classes)
            ->sortBy(fn (array $row): string => ($row['class']->schoolYear->status === 'active' ? '0' : '1').(9999 - $row['class']->schoolYear->year))
            ->groupBy(fn (array $row): string => $row['class']->school_year_id);

        return response()->view('academics.opinions-select', compact('municipality', 'school', 'groups'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function scope(Request $request, string $escola, string $turma): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        abort_unless(app(SchoolAccess::class)->maySeeSchool($request->user(), $municipality, $escola)
            || app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school), 403);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')
            ->with('schoolYear')->findOrFail($turma);
        abort_unless(app(LessonAccess::class)->canViewOpinions($request->user(), $municipality, $school, $class), 403);

        return [$municipality, $school, $class];
    }

    public function index(Request $request, string $municipio, string $escola, string $turma, AssessmentCalculation $calculation): Response
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $input = $request->validate(['periodo' => ['nullable', 'uuid'], 'sem_parecer' => ['nullable', 'boolean'], 'imprimir' => ['nullable', 'boolean']]);
        $year = $class->schoolYear;
        $periods = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->get();
        $period = isset($input['periodo']) ? $periods->firstWhere('id', $input['periodo'])
            : ($periods->first(fn (AcademicPeriod $item): bool => today('America/Sao_Paulo')->betweenIncluded($item->starts_on, $item->ends_on)) ?? $periods->first());
        abort_if(isset($input['periodo']) && $period === null, 404);
        $entries = StudentEnrollment::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
            ->where('school_class_id', $class->id)->where('status', 'active')
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))->with('student:id,full_name')->get()
            ->sortBy(fn (StudentEnrollment $entry): string => Str::lower(Str::ascii($entry->student->full_name)).'|'.$entry->id)->values();
        $policies = $calculation->policies($year->id);
        $code = AssessmentStage::classCode($class);
        $eligible = $entries->filter(fn (StudentEnrollment $entry): bool => AssessmentProvenance::hasOpinion(
            $calculation->forEnrollment($policies, $code, $entry),
        ))->values();
        $hasOpinion = $eligible->isNotEmpty() || AssessmentProvenance::hasOpinion($calculation->forGroup($policies, AssessmentStage::group($code)));
        $latest = $period === null || $eligible->isEmpty() ? collect() : app(EnrollmentAcademicPath::class)
            ->scope(DescriptiveAssessment::query(), $eligible->pluck('id'))
            ->where('academic_period_id', $period->id)->selectRaw('DISTINCT ON (student_enrollment_id) descriptive_assessments.*')
            ->orderBy('student_enrollment_id')->orderByDesc('revision')->get()->keyBy('student_enrollment_id');
        $roles = app(AssessmentRecordsService::class)->roles($request, $municipality->id, $school->id);
        $stages = $eligible->mapWithKeys(fn (StudentEnrollment $entry): array => [$entry->id => AssessmentStage::forEnrollment($code, $entry)]);
        $windows = $period === null ? [] : app(AssessmentLaunchWindows::class)->resolveMany($period, $school->id, $stages->values()->all());
        $canAuthor = $canReview = false;
        if ($period !== null) {
            $date = today()->min($period->ends_on);
            $state = app(DiaryCalendar::class)->state($class, $date);
            $available = $state['dateAllowed'] && $date->gte($period->starts_on) && ! $state['yearClosed']
                && ! in_array($state['schoolYearStatus'], ['planned', 'completed'], true);
            $canAuthor = $available && $period->closed_at === null
                && app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date);
            $canReview = $available && in_array('school_coordinator', $roles, true);
        }
        $total = $eligible->count();
        $completed = $latest->count();
        $missingOnly = $request->boolean('sem_parecer');
        $rows = $eligible->map(fn (StudentEnrollment $entry): array => [
            'entry' => $entry, 'policy' => $calculation->forEnrollment($policies, $code, $entry), 'latest' => $latest->get($entry->id),
            'window' => $windows[$stages[$entry->id] ?? ''] ?? ['closed' => false, 'label' => null, 'warning' => false],
        ]);
        if ($request->boolean('imprimir')) {
            $rows = $rows->filter(fn (array $row): bool => $row['latest'] !== null)->values();

            return response()->view('academics.opinions-print', compact('municipality', 'school', 'class', 'year', 'period', 'rows'))
                ->header('Cache-Control', 'private, no-store');
        }
        if ($missingOnly) {
            $rows = $rows->filter(fn (array $row): bool => $row['latest'] === null)->values();
        }

        return response()->view('academics.opinions', compact('municipality', 'school', 'class', 'year', 'periods', 'period',
            'rows', 'total', 'completed', 'hasOpinion', 'canAuthor', 'canReview', 'missingOnly', 'windows'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, AssessmentCalculation $calculation, AssessmentRecordsService $records): RedirectResponse
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $selection = $request->validate(['matricula' => ['required', 'uuid'], 'periodo' => ['required', 'uuid'], 'sem_parecer' => ['nullable', 'boolean']]);
        $entry = StudentEnrollment::query()->where('school_id', $school->id)->where('school_year_id', $class->school_year_id)
            ->where('school_class_id', $class->id)->where('status', 'active')->whereHas('student', fn ($q) => $q->whereNull('deleted_at'))
            ->with(['schoolClass', 'schoolYear', 'student'])->findOrFail($selection['matricula']);
        AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->findOrFail($selection['periodo']);
        $params = ['municipio' => $municipio, 'escola' => $escola, 'turma' => $turma, 'periodo' => $selection['periodo']];
        try {
            $records->store($request, $municipality, $school, $entry, $calculation, $class->id);
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return redirect()->route('school.classes.opinions.index', [...$params, 'sem_parecer' => $request->boolean('sem_parecer') ? 1 : 0], 303)
                ->withFragment('matricula-'.$entry->id)->withErrors($exception->errors())
                // Texto digitado não se perde quando a gravação é recusada.
                ->withInput($request->only('matricula', 'opinion', 'reason'));
        }

        // A nova versão deixa de ser pendente; mostrar a linha recém-gravada.
        return redirect()->route('school.classes.opinions.index', $params, 303)
            ->withFragment('matricula-'.$entry->id)->with('status', 'Registro salvo com autoria e proveniência preservadas.');
    }
}
