<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentProvenance;
use App\Academics\AssessmentStage;
use App\Academics\DiaryCalendar;
use App\Academics\EnrollmentAcademicPath;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\ExternalAssessmentEquivalence;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    private function roles(Request $request, string $municipalityId, string $schoolId): array
    {
        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $request->user()->id)->where('membership.municipality_id', $municipalityId)
            ->where('membership.status', 'active')->where('scope.school_id', $schoolId)->pluck('membership.role')->all();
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
        $policy = $calculation->forEnrollment($calculation->policies($year->id), AssessmentStage::classCode($class), $enrollment);
        $roles = $this->roles($request, $municipality->id, $school->id);
        $date = today()->min($period->ends_on);
        $state = app(DiaryCalendar::class)->state($class, $date);
        $available = $state['dateAllowed'] && $date->gte($period->starts_on) && ! $state['yearClosed'];
        $canAuthor = $available && $period->closed_at === null && app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date);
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
            'policy', 'canAuthor', 'canReview', 'canIntake', 'canDecide', 'opinions', 'external', 'components', 'hasOpinion', 'state'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno, string $matricula, AssessmentCalculation $calculation): RedirectResponse
    {
        [$municipality, $school, $enrollment] = $this->scope($request, $escola, $aluno, $matricula);
        $data = $request->validate([
            'periodo' => ['required', 'uuid'],
            'action' => ['required', Rule::in(['author', 'review', 'intake', 'equivalence'])],
            'policy_version' => ['required', 'integer', 'min:0'],
            'revision' => ['required_if:action,author,review,equivalence', 'nullable', 'integer', 'min:0'],
            'opinion' => ['required_if:action,author', 'nullable', 'string', 'max:4000'],
            'external_id' => ['required_if:action,equivalence', 'nullable', 'uuid'],
            'component' => ['required_if:action,intake', 'nullable', 'uuid'],
            'source_school' => ['required_if:action,intake', 'nullable', 'string', 'max:180'],
            'source_document' => ['required_if:action,intake', 'nullable', 'string', 'max:180'],
            'source_grade' => ['required_if:action,intake', 'nullable', 'string', 'max:40'],
            'source_scale' => ['required_if:action,intake', 'nullable', 'string', 'max:80'],
            'equivalent_grade' => ['present_if:action,equivalence', 'nullable', 'string', 'max:40'],
            'reason' => ['required_if:action,equivalence', 'nullable', 'string', 'max:500'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $enrollment, $calculation, $data): void {
            $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($enrollment->school_class_id);
            $year = app(SchoolYearWriteGuard::class)->lock($class->school_year_id);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->lockForUpdate()->findOrFail($data['periodo']);
            $date = today()->min($period->ends_on);
            $calendar = app(DiaryCalendar::class);
            $state = $calendar->state($class, $date, true);
            $state['dateAllowed'] = $state['dateAllowed'] && $date->gte($period->starts_on);
            $state['periodClosed'] = $period->closed_at !== null;
            $reason = $calendar->authorize($state, $data['action'] !== 'author', $data['action'] === 'equivalence',
                app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), $data['reason'] ?? null, 'periodo');
            $entry = StudentEnrollment::query()->where('school_class_id', $class->id)->where('school_year_id', $year->id)
                ->where('school_id', $school->id)->where('student_id', $enrollment->student_id)->where('status', 'active')
                ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))->lockForUpdate()->findOrFail($enrollment->id);
            abort_unless(app(LessonAccess::class)->canViewReport($request->user(), $municipality, $school, $entry), 403);
            $policy = $calculation->forEnrollment($calculation->policies($year->id), AssessmentStage::classCode($class), $entry);
            if ($policy['version'] !== (int) $data['policy_version']) {
                throw ValidationException::withMessages(['policy_version' => 'A política mudou. Atualize a página.']);
            }
            $roles = $this->roles($request, $municipality->id, $school->id);
            $action = $data['action'];
            abort_unless(match ($action) {
                'author' => app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date),
                'review' => in_array('school_coordinator', $roles, true),
                'intake' => in_array('school_secretary', $roles, true),
                'equivalence' => in_array('school_director', $roles, true),
            }, 403);
            // Receber documento histórico não altera nota local. Após fechar,
            // a recepção também exige motivo e 2FA recente; autoria permanece vedada.
            if (in_array($action, ['author', 'review'], true)) {
                if (! AssessmentProvenance::hasOpinion($policy)) {
                    throw ValidationException::withMessages(['action' => 'A política da etapa não prevê parecer descritivo.']);
                }
                $previous = DescriptiveAssessment::query()->where('student_enrollment_id', $entry->id)
                    ->where('academic_period_id', $period->id)
                    ->orderByDesc('revision')->first();
                if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                    throw ValidationException::withMessages(['revision' => 'Parecer alterado. Atualize a página.']);
                }
                if ($action === 'review') {
                    if ($previous === null || $previous->reviewed_at !== null || $previous->school_class_id !== $class->id) {
                        throw ValidationException::withMessages(['revision' => 'Não há parecer vigente pendente de revisão.']);
                    }
                    $before = $previous->toArray();
                    $previous->forceFill(['reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_reason' => $reason])->save();
                    app(AuditTrail::class)->record('tenant', 'academic.descriptive.reviewed', DescriptiveAssessment::class, $previous->id,
                        $before, [...$previous->toArray(), 'reason_changed' => $reason !== null]);

                    return;
                }
                $opinion = trim($data['opinion']);
                if ($opinion === '') {
                    throw ValidationException::withMessages(['opinion' => 'Informe o parecer descritivo.']);
                }
                $record = DescriptiveAssessment::query()->create([
                    'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $class->id,
                    'academic_period_id' => $period->id, 'assessment_policy_id' => $policy['id'],
                    'revision' => ($previous?->revision ?? 0) + 1, 'opinion' => $opinion,
                    'author_id' => $request->user()->id, 'created_at' => now(),
                ]);
                app(AuditTrail::class)->record('tenant', 'academic.descriptive.authored', DescriptiveAssessment::class, $record->id,
                    $previous?->toArray(), $record->toArray());

                return;
            }
            if ($action === 'intake') {
                $component = CurricularComponent::query()->where('active', true)->findOrFail($data['component']);
                foreach (['source_school', 'source_document', 'source_grade', 'source_scale'] as $field) {
                    if (trim($data[$field]) === '') {
                        throw ValidationException::withMessages([$field => 'Informe o valor original do documento.']);
                    }
                }
                $record = ExternalAssessment::query()->create([
                    'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $class->id,
                    'academic_period_id' => $period->id, 'curricular_component_id' => $component->id,
                    'source_school' => trim($data['source_school']), 'source_document' => trim($data['source_document']),
                    'source_grade' => trim($data['source_grade']), 'source_scale' => trim($data['source_scale']),
                    'recorded_by' => $request->user()->id, 'created_at' => now(), 'intake_reason' => $reason,
                ]);
                app(AuditTrail::class)->record('tenant', 'academic.external_assessment.received', ExternalAssessment::class, $record->id,
                    null, [...$record->toArray(), 'reason_changed' => $reason !== null]);

                return;
            }
            $record = ExternalAssessment::query()->where('student_enrollment_id', $entry->id)->where('school_class_id', $class->id)
                ->where('academic_period_id', $period->id)->lockForUpdate()->findOrFail($data['external_id']);
            $previous = $record->equivalences()->orderByDesc('revision')->first();
            if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'Equivalência alterada. Atualize a página.']);
            }
            $grade = $data['equivalent_grade'] ?? null;
            if ($grade !== null && $grade !== '') {
                $valid = $policy['form'] === 'concept' ? in_array($grade, $policy['concepts'], true) : $calculation->validGrade($grade, $policy);
                if (! $valid) {
                    throw ValidationException::withMessages(['equivalent_grade' => 'Equivalência incompatível com a política da etapa.']);
                }
            }
            $decision = $record->equivalences()->create([
                'id' => Str::uuid()->toString(), 'assessment_policy_id' => $policy['id'],
                'revision' => ($previous?->revision ?? 0) + 1, 'equivalent_grade' => $grade,
                'reason' => $reason, 'decided_by' => $request->user()->id, 'created_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.external_assessment.equivalence', ExternalAssessmentEquivalence::class,
                $decision->id, $previous?->toArray(), [...$decision->toArray(), 'reason_changed' => true]);
        });

        return redirect()->route('school.students.assessment-records.index', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $aluno,
            'matricula' => $matricula, 'periodo' => $data['periodo'],
        ])->with('status', 'Registro salvo com autoria e proveniência preservadas.');
    }
}
